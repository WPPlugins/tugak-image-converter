<?php
/**
 * Tugak Image Converter – jednoduchý zapisovač ZIP (metóda STORE, bez ZIP64).
 *
 * Prečo vlastný: ZipArchive pri každom close() prepíše celý archív, takže cena jedného kroku rastie
 * s veľkosťou zálohy (na pomalom disku to znamená kroky v minútach a vypršanie spojenia).
 * Tento zapisovač iba pripája na koniec súboru: cena kroku nezávisí od veľkosti archívu a návrat po páde
 * je presný – súbor sa vždy odreže na posledný uložený stav.
 *
 * Obrázky sa aj tak nekomprimujú (JPG/PNG), preto STORE. Limity (ošetrené v kóde, žiadny ZIP64):
 *  – najviac MAX_ENTRIES súborov v jednej časti,
 *  – jeden súbor najviac ~4 GB,
 *  – jedna časť najviac ~4 GB (volajúci ju zatvára skôr).
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- large backup and ZIP files are written and moved in small resumable steps inside the plugin's own folder in uploads; WP_Filesystem cannot stream, append or move atomically.

class TUGAIMCO_Zip_Writer {

    const MAX_ENTRIES = 60000;
    const MAX_FILE    = 4293918720; // 4 GiB - 1 MiB

    private $df; // dátový súbor (.zip.part)
    private $cf; // súbor s položkami centrálneho adresára (.cd)
    private $s;  // stav: size, cd, entries, closed

    public static function new_state() {
        return [ 'size' => 0, 'cd' => 0, 'entries' => 0, 'closed' => false ];
    }

    /** Otvorí časť a odreže oba súbory na uložený stav (návrat po páde). */
    public function __construct( $data_path, $cd_path, array $state ) {
        $this->s  = $state + self::new_state();
        $this->df = @fopen( $data_path, 'c+b' );
        $this->cf = @fopen( $cd_path, 'c+b' );
        if ( ! $this->df || ! $this->cf ) {
            throw new Exception( esc_html( __( 'Cannot write to the temporary backup file.', 'tugak-image-converter' ) ));
        }
        ftruncate( $this->df, (int) $this->s['size'] );
        ftruncate( $this->cf, (int) $this->s['cd'] );
        fseek( $this->df, (int) $this->s['size'] );
        fseek( $this->cf, (int) $this->s['cd'] );
        $this->s['closed'] = false;
    }

    public function state() {
        return $this->s;
    }

    public function size() {
        return (int) $this->s['size'];
    }

    public function entries() {
        return (int) $this->s['entries'];
    }

    public function close() {
        if ( $this->df ) {
            @fflush( $this->df );
            fclose( $this->df );
            $this->df = null;
        }
        if ( $this->cf ) {
            @fflush( $this->cf );
            fclose( $this->cf );
            $this->cf = null;
        }
    }

    private function fw( $fh, $data ) {
        $len = strlen( $data );
        $w   = @fwrite( $fh, $data );
        if ( false === $w || $w < $len ) {
            throw new Exception( esc_html( __( 'Writing to disk failed (disk full?).', 'tugak-image-converter' ) ));
        }
    }

    private static function dos( $ts ) {
        $y = (int) gmdate( 'Y', $ts );
        if ( $y < 1980 ) {
            return [ 0, ( 1 << 5 ) | 1 ]; // 1980-01-01 00:00
        }
        $time = ( (int) gmdate( 'G', $ts ) << 11 ) | ( (int) gmdate( 'i', $ts ) << 5 ) | (int) ( (int) gmdate( 's', $ts ) / 2 );
        $date = ( ( $y - 1980 ) << 9 ) | ( (int) gmdate( 'n', $ts ) << 5 ) | (int) gmdate( 'j', $ts );
        return [ $time, $date ];
    }

    private function local_header( $name, $ts, $crc, $size ) {
        list( $t, $d ) = self::dos( $ts );
        return pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $t, $d, $crc, $size, $size, strlen( $name ), 0 ) . $name;
    }

    private function cd_record( $name, $ts, $crc, $size, $offset ) {
        list( $t, $d ) = self::dos( $ts );
        return pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x031E, 20, 0x0800, 0, $t, $d, $crc, $size, $size, strlen( $name ), 0, 0, 0, 0, 0x81A40000, $offset ) . $name;
    }

    private function rollback( $off ) {
        ftruncate( $this->df, $off );
        fseek( $this->df, $off );
    }

    /** Vráti počet zapísaných bajtov, alebo false (súbor sa nedal prečítať – nič sa nezapíše). Chyby zápisu hlási výnimkou. */
    public function add_file( $name, $abs ) {
        if ( '' === $name || $this->s['entries'] >= self::MAX_ENTRIES ) {
            return false;
        }
        $src = @fopen( $abs, 'rb' );
        if ( ! $src ) {
            return false;
        }
        $st = fstat( $src );
        if ( ! $st || $st['size'] > self::MAX_FILE ) {
            fclose( $src );
            return false;
        }
        $off = (int) $this->s['size'];
        if ( $off > self::MAX_FILE ) {
            fclose( $src );
            throw new Exception( esc_html( __( 'A backup part is too large.', 'tugak-image-converter' ) ));
        }
        $hdr = $this->local_header( $name, (int) $st['mtime'], 0, 0 );
        $this->fw( $this->df, $hdr );
        $ctx   = hash_init( 'crc32b' );
        $total = 0;
        while ( ! feof( $src ) ) {
            $chunk = fread( $src, 1048576 );
            if ( false === $chunk ) {
                fclose( $src );
                $this->rollback( $off );
                return false; // chyba čítania uprostred súboru – súbor sa preskočí
            }
            if ( '' === $chunk ) {
                break;
            }
            hash_update( $ctx, $chunk );
            $total += strlen( $chunk );
            if ( $total > self::MAX_FILE ) {
                fclose( $src );
                $this->rollback( $off );
                return false;
            }
            $this->fw( $this->df, $chunk );
        }
        fclose( $src );
        $crc = (int) unpack( 'N', hash_final( $ctx, true ) )[1];
        // doplnenie CRC a veľkostí do lokálnej hlavičky
        fseek( $this->df, $off + 14 );
        $this->fw( $this->df, pack( 'VVV', $crc, $total, $total ) );
        $end = $off + strlen( $hdr ) + $total;
        fseek( $this->df, $end );
        $rec = $this->cd_record( $name, (int) $st['mtime'], $crc, $total, $off );
        $this->fw( $this->cf, $rec );
        $this->s['size']    = $end;
        $this->s['cd']     += strlen( $rec );
        $this->s['entries']++;
        return $total;
    }

    public function add_string( $name, $content ) {
        $off = (int) $this->s['size'];
        $now = time();
        $crc = crc32( $content ) & 0xFFFFFFFF;
        $hdr = $this->local_header( $name, $now, $crc, strlen( $content ) );
        $this->fw( $this->df, $hdr );
        $this->fw( $this->df, $content );
        $rec = $this->cd_record( $name, $now, $crc, strlen( $content ), $off );
        $this->fw( $this->cf, $rec );
        $this->s['size']    = $off + strlen( $hdr ) + strlen( $content );
        $this->s['cd']     += strlen( $rec );
        $this->s['entries']++;
    }

    /** Zapíše centrálny adresár a koncový záznam. Opakovateľné (po páde sa súbor odreže na uložený stav). */
    public function finalize() {
        $size = (int) $this->s['size'];
        $cd   = (int) $this->s['cd'];
        fseek( $this->cf, 0 );
        $copied = 0;
        while ( $copied < $cd ) {
            $chunk = fread( $this->cf, min( 1048576, $cd - $copied ) );
            if ( false === $chunk || '' === $chunk ) {
                throw new Exception( esc_html( __( 'The backup file list is damaged.', 'tugak-image-converter' ) ));
            }
            $this->fw( $this->df, $chunk );
            $copied += strlen( $chunk );
        }
        $n = (int) $this->s['entries'];
        $this->fw( $this->df, pack( 'VvvvvVVv', 0x06054b50, 0, 0, $n, $n, $cd, $size, 0 ) );
        $this->s['size']   = $size + $cd + 22;
        $this->s['closed'] = true;
        fseek( $this->cf, $cd );
    }
}
