<?php
declare( strict_types=1 );

/**
 * Tugak Suite — spoločné rozhranie rodiny Tugak pluginov.
 *
 * Jeden súbor, ktorý rodina zdieľa: registruje spoločné menu "tugak" (pozícia 59),
 * renderuje prehľad rodiny (karty, Install/Activate/Deactivate/Uninstall, jazyk,
 * päta) a vedie katalóg rodiny. Všetky akcie sú odkazy do štandardných flow
 * WordPressu s nonce a schopnosťou; nič sa tu nedeaktivuje ním samotným.
 *
 * Author: Amarantine
 * URI: https://amarantine.dev/
 * License: GPLv2 or later
 *
 * Kanonický zdroj: tugak-settings/code/suite/ (suite.php, suite.css, languages/).
 * Každý plugin nesie identickú kópiu v includes/Suite/ — kópia sa v plugine nikdy
 * neupravuje, vždy sa upraví kanonický súbor a synchronizuje. Prvá načítaná kópia
 * vyhrá (stráž nižšie), preto zmiešané verzie pluginov bezpečne koexistujú.
 *
 * @package TugakSuite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Priamy prístup do súboru mimo WordPressu.
}

if ( ! defined( 'TUGAK_SUITE_API_VERSION' ) ) {
	define( 'TUGAK_SUITE_API_VERSION', '1.0.0' );

	/*
	 * Pozor: všetky funkcie musia byť VNÚTRI tohto bloku (podmienená deklarácia).
	 * PHP 8.4 viaže nepodmienené top-level funkcie už pri kompilácii (early binding),
	 * takže klasická stráž „if (defined(...)) return;“ s funkciami mimo bloku FATÁLNE
	 * zlyhá (redeclare) pri dvoch kópiách skôr, než sa stráž vôbec vykoná.
	 */

	/**
	 * Registruje plugin do rodinnej Suite. Volá hostiteľský plugin pri načítaní.
	 *
	 * @param array $args slug (podmenu, napr. 'tugak-seo'), name ('Tugak SEO'),
	 *                    render (callable — obrazovka pluginu), card_description (voliteľné).
	 */
	function tugak_suite_register( array $args ): void {
		static $seq    = 0;
		static $hooked = false;

		$slug = is_string( $args['slug'] ?? null ) ? (string) preg_replace( '/[^a-z0-9\-_]/', '', strtolower( $args['slug'] ) ) : '';
		$name = is_string( $args['name'] ?? null ) ? trim( wp_strip_all_tags( $args['name'] ) ) : '';
		if ( '' === $slug || '' === $name || ! isset( $args['render'] ) ) {
			return; // Bez slugu, názvu a callbacku obrazovky niet čo registrovať.
		}
		if ( 'tugak' === $slug || ! is_callable( $args['render'] ) ) {
			return; // Slug rodiča a nevolateľný render by rozbili menu rodiny.
		}

		$GLOBALS['tugak_suite_plugins'][ $slug ] = [
			'seq'  => ++$seq,
			'args' => [
				'slug'             => $slug,
				'name'             => $name,
				'render'           => $args['render'],
				'card_description' => is_string( $args['card_description'] ?? null ) ? wp_strip_all_tags( $args['card_description'] ) : '',
				// Voliteľne: kto smie stránku otvoriť, ak to nemá byť len správca.
				'capability'       => is_string( $args['capability'] ?? null ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $args['capability'] ) ) : '',
				'icon'             => is_string( $args['icon'] ?? null ) ? $args['icon'] : '',
			],
		];

		if ( $hooked ) {
			return;
		}
		$hooked = true;

		add_filter( 'load_textdomain_mofile', 'tugak_suite_translation_mofile', 10, 2 );
		load_plugin_textdomain( 'tugak-image-converter', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Family language choice: the file is picked by tugak_suite_translation_mofile().

		add_action( 'admin_menu', 'tugak_suite_load_texts', 8 ); // Hostiteľ si na init načítava vlastné texty a tie zo Suite by sa stratili.
		add_action( 'admin_menu', 'tugak_suite_register_menu', 9 );
		add_action( 'admin_menu', 'tugak_suite_finalize_menu_hook', 100 ); // Po starších finalizéroch pluginov (99): Suite má posledné slovo.
		add_action( 'admin_init', 'tugak_suite_handle_actions' );
		add_action( 'admin_enqueue_scripts', 'tugak_suite_enqueue_assets' );
	}

	/** Katalóg rodiny: názov, popis, wp.org slug, súbor pluginu, web, typ, plánované. */
	function tugak_suite_catalog(): array {
		return [
			'tugak-seo'            => [
				'name'        => __( 'Tugak SEO', 'tugak-image-converter' ),
				'description' => __( 'Titles, schema, sitemaps, redirects and 404 monitoring.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-seo/tugak-seo.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-image-converter' => [
				'name'        => __( 'Tugak Image Converter', 'tugak-image-converter' ),
				'description' => __( 'Convert JPG and PNG images to WebP.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-image-converter/tugak-image-converter.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-slider'         => [
				'name'        => __( 'Tugak Slider', 'tugak-image-converter' ),
				'description' => __( 'Responsive slider with swipe and dot navigation.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-slider/tugak-slider.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-seo-pro'        => [
				'name'        => __( 'Tugak SEO Pro', 'tugak-image-converter' ),
				'description' => __( 'Advanced SEO tools for professionals.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-seo-pro/tugak-seo-pro.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'pro',
				'pro_url'     => 'https://amarantine.dev/',
				'planned'     => false,
			],
			'tugak-font-converter' => [
				'name'        => __( 'Tugak Font Converter', 'tugak-image-converter' ),
				'description' => __( 'Convert fonts to WOFF2 and upload them safely.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-font-converter/tugak-font-converter.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-cursor'         => [
				'name'        => __( 'Tugak Cursor', 'tugak-image-converter' ),
				'description' => __( 'Custom cursor with shapes, images and filters.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-cursor/tugak-cursor.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-posts'          => [
				'name'        => __( 'Tugak Posts', 'tugak-image-converter' ),
				'description' => __( 'Editorial list of posts with a shortcode.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-posts/tugak-posts.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-posts-pro'      => [
				'name'        => __( 'Tugak Posts Pro', 'tugak-image-converter' ),
				'description' => __( 'More layout and appearance options for Tugak Posts.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-posts-pro/tugak-posts-pro.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'pro',
				'pro_url'     => 'https://amarantine.dev/',
				'planned'     => false,
			],
			'tugak-ticker'         => [
				'name'        => __( 'Tugak Ticker', 'tugak-image-converter' ),
				'description' => __( 'News ticker from your posts and RSS feeds.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-ticker/tugak-ticker.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-safe-svg'       => [
				'name'        => __( 'Tugak Safe SVG', 'tugak-image-converter' ),
				'description' => __( 'Safe SVG uploads with sanitizing.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-safe-svg/tugak-safe-svg.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-newsletter'     => [
				'name'        => __( 'Tugak Newsletter', 'tugak-image-converter' ),
				'description' => __( 'Signup forms, double opt-in and an email editor.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-newsletter/tugak-newsletter.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-speed'          => [
				'name'        => __( 'Tugak Speed', 'tugak-image-converter' ),
				'description' => __( 'Loads the main picture of the front page first and leaves off-screen pictures for later.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-speed/tugak-speed.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => false,
			],
			'tugak-debug-log'      => [
				'name'        => __( 'Tugak Debug Log', 'tugak-image-converter' ),
				'description' => __( 'Read, search, download and empty debug.log without FTP.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => 'tugak-debug-log/tugak-debug-log.php',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => true,
			],
			'tugak-media'          => [
				'name'        => __( 'Media manager', 'tugak-image-converter' ),
				'description' => __( 'Media library tools for editors.', 'tugak-image-converter' ),
				'wporg'       => '',
				'file'        => '',
				'site'        => 'https://amarantine.dev/',
				'type'        => 'free',
				'pro_url'     => '',
				'planned'     => true,
			],
		];
	}

	/** Rodič "tugak" + podmenu registrovaných pluginov; beží skoro na admin_menu. */
	function tugak_suite_register_menu(): void {
		static $built_seq = 0;

		if ( empty( $GLOBALS['admin_page_hooks']['tugak'] ) ) {
			add_menu_page(
				__( 'Tugak', 'tugak-image-converter' ),
				__( 'Tugak', 'tugak-image-converter' ),
				tugak_suite_menu_capability(),
				'tugak',
				'tugak_suite_render_entry',
				tugak_suite_parent_icon(),
				59
			);
		}

		foreach ( (array) ( $GLOBALS['tugak_suite_plugins'] ?? [] ) as $slug => $plugin ) {
			$seq = (int) ( $plugin['seq'] ?? 0 );
			if ( $seq <= $built_seq ) {
				continue; // Položka je už v tomto builde menu; rebuild berie len novo zaregistrované.
			}
			$built_seq = max( $built_seq, $seq );
			$cap      = '' !== (string) ( $plugin['args']['capability'] ?? '' ) ? (string) $plugin['args']['capability'] : 'manage_options';
			add_submenu_page( 'tugak', $plugin['args']['name'], $plugin['args']['name'], $cap, $slug, $plugin['args']['render'] );
		}
	}

	/** Posledný na admin_menu (priorita 100): self-link → Overview, sort podmenu, štítok rodiča. */
	function tugak_suite_finalize_menu_hook(): void {
		tugak_suite_finalize_menu();
		tugak_suite_own_parent_page();
	}

	/**
	 * Prehľad rodiny (2+ pluginy) kreslí vždy Suite. Plugin so starším vlastným menu mohol
	 * obrazovku „tugak“ zaregistrovať skôr a prehľad by ukazoval len pluginy, ktoré sám pozná.
	 * Týka sa výhradne vykreslenia rodinnej obrazovky, nikdy oznamov ani cudzích hookov.
	 */
	function tugak_suite_own_parent_page(): void {
		global $submenu, $wp_filter;
		$items = array_filter( (array) ( $submenu['tugak'] ?? [] ), static fn( $item ): bool => isset( $item[2] ) && 'tugak' !== $item[2] );
		if ( count( $items ) < 2 ) {
			return;
		}
		$hook = 'toplevel_page_tugak';
		foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : [] as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				remove_action( $hook, $callback['function'], $priority );
			}
		}
		add_action( $hook, 'tugak_suite_render_entry' );
	}

	/**
	 * Doladí menu rodiny: nahradí duplicitný self-link WordPressu pod rodičom položkou
	 * „Overview“ (len pri 2+ pluginoch, vždy prvá, mimo radenia), zoradí podmenu (dĺžka
	 * názvu / abeceda podľa prepínača používateľa) a premenuje rodiča — jeden plugin
	 * zobrazí svoj názov, dva a viac "Tugak Suite".
	 * Idempotentné, bezpečné v každom plugine rodiny.
	 */
	function tugak_suite_finalize_menu(): void {
		global $menu, $submenu;
		if ( ! isset( $submenu['tugak'] ) || ! is_array( $submenu['tugak'] ) ) {
			return;
		}

		$real = [];
		foreach ( $submenu['tugak'] as $item ) {
			if ( isset( $item[2] ) && 'tugak' !== $item[2] ) {
				$real[] = $item;
			}
		}
		$sort = tugak_suite_sort();
		usort( $real, static fn( array $a, array $b ): int => 'alpha' === $sort
			? strcmp( (string) $a[0], (string) $b[0] )
			: strlen( (string) $a[0] ) <=> strlen( (string) $b[0] ) );

		$count = count( $real );
		// Pri 2+ pluginoch ostáva ako PRVÁ podpoložka „Overview“ so slugom rodiča: WordPress
		// vedie odkaz top-level položky na prvú podpoložku, takže klik na „Tugak Suite“
		// otvorí prehľad rodiny. Do radenia nevstupuje. Pri jedinom plugine sa nepridáva
		// (pravidlo 1: otvorí sa priamo obrazovka pluginu).
		$label = $count > 1 ? __( 'Tugak Suite', 'tugak-image-converter' ) : '';
		if ( $count > 1 ) {
			array_unshift( $real, [ __( 'Overview', 'tugak-image-converter' ), 'manage_options', 'tugak', __( 'Tugak Suite', 'tugak-image-converter' ) ] );
		}
		$submenu['tugak'] = $real;

		if ( 0 === $count || ! is_array( $menu ?? null ) ) {
			return;
		}
		if ( 1 === $count ) {
			$label = wp_strip_all_tags( (string) $real[0][0] );
		}
		foreach ( $menu as $key => $top ) {
			if ( isset( $top[2] ) && 'tugak' === $top[2] ) {
				$menu[ $key ][0] = $label;
				break;
			}
		}
	}

	/** Aktívny režim radenia používateľa (user meta): 'alpha' alebo 'length'. */
	function tugak_suite_sort(): string {
		$saved = get_user_meta( get_current_user_id(), '_tugak_suite_sort', true );
		return ( is_string( $saved ) && 'alpha' === $saved ) ? 'alpha' : 'length';
	}

	/** Jednofarebná ikona rodiny z assets hostiteľa; fallback dashicon. */
	function tugak_suite_parent_icon(): string {
		foreach ( [ dirname( __DIR__, 2 ), dirname( __DIR__ ) ] as $root ) {
			$file = $root . '/assets/icon-menu.svg';
			if ( is_file( $file ) && is_readable( $file ) ) {
				$svg = file_get_contents( $file );
				if ( is_string( $svg ) && '' !== $svg && strlen( $svg ) < 60000 && false !== strpos( $svg, '<svg' ) ) {
					return 'data:image/svg+xml;base64,' . base64_encode( $svg );
				}
			}
		}
		return 'dashicons-superhero';
	}

	/** admin_init: prepínač radenia + uloženie jazyka rodiny (POST, nonce, schopnosť). */
	function tugak_suite_handle_actions(): void {
		tugak_suite_maybe_set_sort();

		$action = is_string( $_POST['action'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : '';
		if ( 'tugak_suite_lang' !== $action ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tugak_suite_lang' ) ) {
			return;
		}
		$locale = is_string( $_POST['tugak_suite_locale'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['tugak_suite_locale'] ) ) : '';
		if ( in_array( $locale, [ 'auto', 'en_US', 'sk_SK', 'es_ES' ], true ) ) {
			update_option( 'tugak_suite_locale', $locale, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=tugak' ) );
		exit;
	}

	/** Uloží prepínač radenia z GET (page=tugak&tugak_set_sort=…&_wpnonce=…). */
	function tugak_suite_maybe_set_sort(): void {
		$sort = is_string( $_GET['tugak_set_sort'] ?? null ) ? sanitize_key( wp_unslash( $_GET['tugak_set_sort'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only whitelist check; the change itself is verified with check_admin_referer() below.
		if ( ! in_array( $sort, [ 'alpha', 'length' ], true ) ) {
			return; // Bez parametra alebo s cudzou hodnotou sa nič nedeje (bez wp_die).
		}
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tugak_set_sort' ) ) {
			return;
		}
		$user = get_current_user_id();
		if ( $user ) {
			if ( 'alpha' === $sort ) {
				update_user_meta( $user, '_tugak_suite_sort', 'alpha' );
			} else {
				delete_user_meta( $user, '_tugak_suite_sort' );
			}
		}
	}

	/**
	 * Rozhodovací reťazec jazyka každého pluginu rodiny:
	 * vlastné nastavenie pluginu → voľba rodiny (option) → jazyk webu.
	 * Varianty španielčiny (es_*) sa normalizujú na es_ES (jediný .mo rodiny).
	 */
	function tugak_suite_resolve_locale( string $plugin_override = '' ): string {
		$languages = [ 'en_US', 'sk_SK', 'es_ES' ];
		if ( in_array( $plugin_override, $languages, true ) ) {
			return $plugin_override;
		}
		$suite = get_option( 'tugak_suite_locale', 'auto' );
		if ( is_string( $suite ) && in_array( $suite, $languages, true ) ) {
			return $suite;
		}
		$site = get_locale();
		if ( ! is_string( $site ) || '' === $site ) {
			return 'en_US';
		}
		return ( 'es' === $site || 0 === strpos( $site, 'es_' ) ) ? 'es_ES' : $site;
	}

	/**
	 * Presmeruje .mo súbor domény tugak-suite podľa voľby rodiny (audit A).
	 * WordPress 7.x (JIT preklady) už filter plugin_locale nepoužíva —
	 * load_textdomain_mofile sa volá pri lenivom načítaní pre aktuálnu locale
	 * webu, takže tu cestu súboru nahradíme jazykom zvoleným pre rodinu
	 * (reťazec: voľba rodiny → jazyk webu; varianty es_* → es_ES). English je zdrojový
	 * jazyk bez .mo — vráti sa neexistujúca cesta, takže ostanú zdrojové reťazce. Cudzie
	 * domény (core, hostiteľ, iné pluginy) prechádzajú bez zmeny.
	 */
	function tugak_suite_translation_mofile( string $mofile, string $domain ): string {
		if ( 'tugak-image-converter' !== $domain || ! str_contains( basename( $mofile ), 'tugak-image-converter-' ) ) {
			return $mofile;
		}
		$locale = tugak_suite_resolve_locale();
		$target = dirname( $mofile ) . '/tugak-image-converter-' . $locale . '.mo';
		if ( 'en_US' === $locale ) {
			// Angličtina je zdrojový jazyk, súbor .mo preň neexistuje. Vrátime cestu, ktorá
			// neexistuje, aby sa nenačítal žiadny preklad (inak by ostal .mo jazyka webu).
			return $target;
		}
		if ( basename( $target ) === basename( $mofile ) || ! is_file( $target ) ) {
			return $mofile; // Zvolený jazyk už je aktívny, alebo .mo chýba (iný jazyk bez prekladu).
		}
		return $target;
	}

	/** Textová doména tejto kópie; vo vloženej kópii ju sync-suite.sh prepíše na doménu pluginu. */
	function tugak_suite_textdomain(): string {
		return 'tugak-image-converter';
	}

	/**
	 * Načíta texty Suite v jazyku rodiny. Vložená kópia má spoločnú doménu s hostiteľom, ktorý
	 * môže mať vlastný jazyk, preto sa WordPress o druhý súbor tej istej domény nepostará sám.
	 *
	 * @param mixed $only True: zahodí aj texty hostiteľa (obrazovka prehľadu ich už nepotrebuje).
	 */
	function tugak_suite_load_texts( $only = false ): void {
		$domain = tugak_suite_textdomain();
		if ( true === $only ) {
			unload_textdomain( $domain );
		}
		$file = __DIR__ . '/languages/' . $domain . '-' . tugak_suite_resolve_locale() . '.mo';
		if ( is_file( $file ) ) { // Angličtina je zdrojový jazyk a súbor nemá.
			load_textdomain( $domain, $file );
		}
	}

	/**
	 * Verzia nainštalovaného pluginu (audit D): najprv kontrola reálneho súboru,
	 * bez relatívneho fallbacku — pre neinštalovaný plugin vráti prázdne a nespustí
	 * žiadne upozornenie ani otvorenie neexistujúceho súboru.
	 */
	function tugak_suite_plugin_version( string $file ): string {
		if ( '' === $file ) {
			return '';
		}
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( ! is_file( $path ) ) {
			return '';
		}
		$data = get_plugin_data( $path, false, false );
		return ( is_array( $data ) && is_string( $data['Version'] ?? null ) ) ? $data['Version'] : '';
	}

	/**
	 * Ak používateľ nemá manage_options, ale má právo na nejaký plugin rodiny (redaktor),
	 * musí položku vidieť — inak sa k svojej obrazovke nedostane vôbec. Predvolene
	 * manage_options, teda správanie pre správcov sa nemení.
	 */
	function tugak_suite_menu_capability(): string {
		static $cap = null;
		if ( is_string( $cap ) ) {
			return $cap;
		}
		$cap = 'manage_options';
		if ( current_user_can( 'manage_options' ) ) {
			return $cap;
		}
		foreach ( (array) ( $GLOBALS['tugak_suite_plugins'] ?? [] ) as $plugin ) {
			$own = (string) ( $plugin['args']['capability'] ?? '' );
			if ( '' !== $own && current_user_can( $own ) ) {
				$cap = $own;
				break;
			}
		}
		return $cap;
	}

	/** Vstup rodiča "tugak": jeden plugin → jeho obrazovka, viac → prehľad rodiny. */
	function tugak_suite_render_entry(): void {
		global $submenu;
		// Kto nevidí prehľad rodiny, ide priamo na svoju obrazovku (nikdy na prehľad).
		if ( ! current_user_can( 'manage_options' ) ) {
			foreach ( (array) ( $GLOBALS['tugak_suite_plugins'] ?? [] ) as $plugin ) {
				$own = (string) ( $plugin['args']['capability'] ?? '' );
				if ( '' !== $own && current_user_can( $own ) && is_callable( $plugin['args']['render'] ?? null ) ) {
					call_user_func( $plugin['args']['render'] );
					return;
				}
			}
			wp_die( esc_html__( 'You do not have permission to view this page.', 'tugak-image-converter' ) );
		}
		$real = 0;
		foreach ( (array) ( $submenu['tugak'] ?? [] ) as $item ) {
			if ( isset( $item[2] ) && 'tugak' !== $item[2] ) {
				$real++;
			}
		}
		if ( $real > 1 ) {
			tugak_suite_render_overview();
			return;
		}
		foreach ( (array) ( $GLOBALS['tugak_suite_plugins'] ?? [] ) as $plugin ) {
			if ( is_callable( $plugin['args']['render'] ) ) {
				call_user_func( $plugin['args']['render'] );
				return;
			}
		}
		tugak_suite_render_overview();
	}

	/** Štýly: menu na každej strane adminu, suite.css len na obrazovkách rodiny. */
	function tugak_suite_enqueue_assets( string $hook ): void {
		wp_add_inline_style( 'admin-menu', tugak_suite_menu_css() );
		if ( false === strpos( (string) $hook, 'tugak' ) ) {
			return;
		}
		$css_path = __DIR__ . '/suite.css';
		$css_ver  = TUGAK_SUITE_API_VERSION . ( is_file( $css_path ) ? '.' . (string) filemtime( $css_path ) : '' );
		wp_enqueue_style( 'tugak-suite', plugin_dir_url( __FILE__ ) . 'suite.css', [], $css_ver );
	}

	/** Zarovnanie vlastnej položky menu (WordPress dáva .wp-menu_image pevných 34 px). */
	function tugak_suite_menu_css(): string {
		// Iba odkaz je flex riadok. Flex <li> stláča odkaz aj vysúvacie podmenu (položka ~118 px, text sa láme po písmenách, v zbalenom menu mizne ikona).
		return '#toplevel_page_tugak>a.menu-top{display:flex;align-items:center}'
			. '#toplevel_page_tugak>a.menu-top .wp-menu-image{float:none;flex:0 0 36px;height:34px}'
			. '#toplevel_page_tugak>a.menu-top .wp-menu-name{flex:1 1 auto;min-width:0;padding-left:0}';
	}

	/** ASCII logo rodiny (rovnaké vo všetkých pluginoch). */
	function tugak_suite_logo(): string {
		return <<<'LOGO'
	 _______ _     _  ______ _______ _     _      _______ _     _ _____ _______ _______
	    |    |     | |  ____ |_____| |____/       |______ |     |   |      |    |______
	    |    |_____| |_____| |     | |    \_      ______| |_____| __|__    |    |______
	LOGO;
	}

	/** Zlúči katalóg rodiny s kartami aktívnych pluginov (filter tugak_overview_cards). */
	function tugak_suite_overview_cards( string $sort ): array {
		$cards = [];
		foreach ( (array) apply_filters( 'tugak_suite_catalog', tugak_suite_catalog() ) as $slug => $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['name'] ?? null ) ) {
				continue;
			}
			$cards[ (string) $slug ] = tugak_suite_card_state( (string) $slug, $entry );
		}

		foreach ( (array) apply_filters( 'tugak_overview_cards', [] ) as $card ) {
			if ( ! is_array( $card ) || ! is_string( $card['name'] ?? null ) ) {
				continue;
			}
			$slug = tugak_suite_card_slug( $card, $cards );
			$url  = is_string( $card['url'] ?? null ) ? $card['url'] : '';
			if ( '' !== $slug && isset( $cards[ $slug ] ) ) {
				// Aktívny plugin obohatí svoju katalógovú kartu o URL svojej obrazovky.
				$cards[ $slug ]['url'] = $url;
				if ( is_string( $card['description'] ?? null ) && '' !== $card['description'] ) {
					$cards[ $slug ]['description'] = (string) $card['description'];
				}
			} else {
				// Neznámy plugin rodiny: karta aktívneho pluginu tak ako prišla cez filter.
				$cards[ 'extra-' . $card['name'] ] = [
					'slug'        => '',
					'name'        => (string) $card['name'],
					'description' => is_string( $card['description'] ?? null ) ? (string) $card['description'] : '',
					'wporg'       => '',
					'file'        => '',
					'site'        => 'https://amarantine.dev/',
					'type'        => 'free',
					'pro_url'     => '',
					'planned'     => false,
					'url'         => $url,
					'version'     => '',
					'update'      => '',
					'state'       => 'active',
					'network'     => false,
				];
			}
		}

		$list = array_values( $cards );
		usort( $list, static fn( array $a, array $b ): int => 'alpha' === $sort
			? strcmp( (string) $a['name'], (string) $b['name'] )
			: strlen( (string) $a['name'] ) <=> strlen( (string) $b['name'] ) );
		return $list;
	}

	/** Zaradí kartu z filtra ku katalógu (slug, parameter page= v URL, podľa názvu). */
	function tugak_suite_card_slug( array $card, array $cards ): string {
		$slug = is_string( $card['slug'] ?? null ) ? (string) preg_replace( '/[^a-z0-9\-_]/', '', strtolower( (string) $card['slug'] ) ) : '';
		if ( '' !== $slug && isset( $cards[ $slug ] ) ) {
			return $slug;
		}
		if ( is_string( $card['url'] ?? null ) && preg_match( '/page=([a-z0-9\-_]+)/i', (string) $card['url'], $m ) && isset( $cards[ $m[1] ] ) ) {
			return (string) $m[1];
		}
		$name = (string) $card['name'];
		foreach ( $cards as $known => $c ) {
			if ( (string) $c['name'] === $name ) {
				return (string) $known;
			}
		}
		return '';
	}

	/** Externý odkaz karty: iba https, inak náhrada (odkazy na web rodiny, žiadne javascript:/http:). */
	function tugak_suite_https_url( $url, string $fallback ): string {
		return ( is_string( $url ) && 1 === preg_match( '#^https://[^\s"<>]+$#', $url ) ) ? $url : $fallback;
	}

	/** Stav karty z katalógu: aktívny / nainštalovaný / neinštalovaný + verzia a update. */
	function tugak_suite_card_state( string $slug, array $entry ): array {
		$file    = is_string( $entry['file'] ?? null ) ? $entry['file'] : '';
		$version = '' !== $file ? tugak_suite_plugin_version( $file ) : '';
		$active  = '' !== $file && is_plugin_active( $file );
		$state   = 'missing';
		if ( $active ) {
			$state = 'active';
		} elseif ( '' !== $version ) {
			$state = 'installed';
		}

		$update = '';
		if ( 'missing' !== $state && '' !== $file ) {
			$transient = get_site_transient( 'update_plugins' );
			$new       = $transient->response[ $file ]->new_version ?? '';
			if ( is_string( $new ) && '' !== $new ) {
				$update = $new;
			}
		}

		$site    = tugak_suite_https_url( $entry['site'] ?? '', 'https://amarantine.dev/' );
		$pro_url = tugak_suite_https_url( $entry['pro_url'] ?? '', $site );
		$type    = ( isset( $entry['type'] ) && 'pro' === $entry['type'] ) ? 'pro' : 'free';

		// Inštalovať z wp.org sa smie iba slug rodiny (tugak-*) a nikdy nie Pro (pravidlo 8 wp.org).
		$wporg = is_string( $entry['wporg'] ?? null ) ? $entry['wporg'] : '';
		if ( 'pro' === $type || 1 !== preg_match( '/^tugak-[a-z0-9]+(-[a-z0-9]+)*$/', $wporg ) ) {
			$wporg = '';
		}

		return [
			'slug'        => $slug,
			'name'        => (string) $entry['name'],
			'description' => is_string( $entry['description'] ?? null ) ? (string) $entry['description'] : '',
			'wporg'       => $wporg,
			'file'        => $file,
			'site'        => $site,
			'type'        => $type,
			'pro_url'     => $pro_url,
			'planned'     => ! empty( $entry['planned'] ),
			'url'         => admin_url( 'admin.php?page=' . $slug ),
			'version'     => $version,
			'update'      => $update,
			'state'       => $state,
			'network'     => '' !== $file && is_plugin_active_for_network( $file ),
		];
	}

	/** Prehľad rodiny: hrdina, prepínače, mriežka kariet, päta. */
	function tugak_suite_render_overview(): void {
		tugak_suite_maybe_set_sort();
		$sort  = tugak_suite_sort();
		$cards = tugak_suite_overview_cards( $sort );
		tugak_suite_load_texts( true ); // Až po kartách: ich popisy sú v jazyku jednotlivých pluginov.

		$other        = 'alpha' === $sort ? 'length' : 'alpha';
		$switch_label = 'alpha' === $other ? __( 'Sort alphabetically', 'tugak-image-converter' ) : __( 'Sort by name length', 'tugak-image-converter' );
		$switch_url   = wp_nonce_url( admin_url( 'admin.php?page=tugak&tugak_set_sort=' . $other ), 'tugak_set_sort' );

		$suite_locale = get_option( 'tugak_suite_locale', 'auto' );
		if ( ! is_string( $suite_locale ) ) {
			$suite_locale = 'auto';
		}
		$nonce = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'tugak_suite_lang' ) : '';
		?>
		<div class="wrap tugak-overview">
		<div class="tugak-screen" data-theme="light">
			<header class="tugak-hero">
				<pre class="tugak-hero__logo" aria-hidden="true"><?php echo esc_html( tugak_suite_logo() ); ?></pre>
				<div class="tugak-hero__heading">
					<h1><?php echo esc_html__( 'Tugak Suite', 'tugak-image-converter' ); ?></h1>
					<p class="tugak-hero__tagline"><?php echo esc_html__( 'One admin for the whole family.', 'tugak-image-converter' ); ?></p>
				</div>
				<span class="tugak-hero__ver">Suite <?php echo esc_html( TUGAK_SUITE_API_VERSION ); ?></span>
			</header>

			<div class="tugak-toolbar">
				<p class="tugak-sort"><a href="<?php echo esc_url( $switch_url ); ?>"><?php echo esc_html( $switch_label ); ?></a></p>
				<form class="tugak-lang" method="post">
					<label for="tugak-suite-lang"><?php echo esc_html__( 'Language', 'tugak-image-converter' ); ?></label>
					<select id="tugak-suite-lang" name="tugak_suite_locale">
						<option value="auto"<?php echo 'auto' === $suite_locale ? ' selected' : ''; ?>><?php echo esc_html__( 'Auto', 'tugak-image-converter' ); ?></option>
						<option value="en_US"<?php echo 'en_US' === $suite_locale ? ' selected' : ''; ?>>English</option>
						<option value="sk_SK"<?php echo 'sk_SK' === $suite_locale ? ' selected' : ''; ?>>Slovenčina</option>
						<option value="es_ES"<?php echo 'es_ES' === $suite_locale ? ' selected' : ''; ?>>Español</option>
					</select>
					<input type="hidden" name="action" value="tugak_suite_lang">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $nonce ); ?>">
					<button type="submit" class="tugak-btn tugak-btn--small"><?php echo esc_html__( 'Save', 'tugak-image-converter' ); ?></button>
				</form>
			</div>

			<div class="tugak-cards" id="tugak-cards">
				<?php foreach ( $cards as $card ) : ?>
					<?php tugak_suite_render_card( $card ); ?>
				<?php endforeach; ?>
			</div>

			<footer class="tugak-suite-footer">
				<p><?php
				printf(
					/* translators: 1: web address, 2: e-mail address. */
					esc_html__( 'Web: %1$s · Bug reports: %2$s', 'tugak-image-converter' ),
					'<a href="https://amarantine.dev/">amarantine.dev</a>',
					'<a href="mailto:bichos@amarantine.dev">bichos@amarantine.dev</a>'
				);
				?></p>
			</footer>
		</div>
		</div>
		<?php
	}

	/** Jedna karta rodiny: názov, popis, štítky, verzia, update, akcie. */
	function tugak_suite_render_card( array $card ): void {
		$installed = 'missing' !== $card['state'];
		$dom_id    = 'tugak-confirm-' . preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $card['slug'] ) );
		?>
		<div class="tugak-card<?php echo $installed ? '' : ' tugak-card--inactive'; ?>">
			<h2 class="tugak-card__name">
				<?php echo esc_html( (string) $card['name'] ); ?>
				<?php if ( 'pro' === $card['type'] ) : ?>
					<span class="tugak-card__pro">Pro</span>
				<?php endif; ?>
				<?php if ( ! $installed && ! empty( $card['planned'] ) ) : ?>
					<span class="tugak-card__planned"><?php echo esc_html__( 'Planned', 'tugak-image-converter' ); ?></span>
				<?php endif; ?>
			</h2>
			<?php if ( '' !== (string) $card['description'] ) : ?>
				<p class="tugak-card__desc"><?php echo esc_html( (string) $card['description'] ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== (string) $card['version'] ) : ?>
				<span class="tugak-card__ver"><?php echo esc_html( (string) $card['version'] ); ?></span>
			<?php endif; ?>
			<?php if ( '' !== (string) $card['update'] ) : ?>
				<a class="tugak-badge tugak-badge--update" href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>">
					<?php echo esc_html__( 'Update available', 'tugak-image-converter' ); ?> — <?php echo esc_html( (string) $card['update'] ); ?>
				</a>
			<?php endif; ?>
			<div class="tugak-actions">
				<?php tugak_suite_render_card_actions( $card, (string) $dom_id ); ?>
			</div>
		</div>
		<?php
	}

	/** Akcie karty podľa stavu — výhradne štandardné flow WordPressu s nonce a cap. */
	function tugak_suite_render_card_actions( array $card, string $dom_id ): void {
		// Karty cudzích pluginov z filtra nemajú súbor pluginu — dostanú iba Open.
		$network_blocked = ! empty( $card['network'] ) && ! is_network_admin();
		if ( ! is_string( $card['file'] ?? null ) || '' === $card['file'] ) {
			$network_blocked = true;
		}

		if ( 'active' === $card['state'] ) {
			tugak_suite_action_link( (string) $card['url'], __( 'Open', 'tugak-image-converter' ), 'tugak-btn tugak-btn--primary tugak-btn--small' );
			if ( current_user_can( 'deactivate_plugins' ) && ! $network_blocked ) {
				tugak_suite_action_link(
					wp_nonce_url( self_admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( (string) $card['file'] ) ), 'deactivate-plugin_' . $card['file'] ),
					__( 'Deactivate', 'tugak-image-converter' )
				);
			}
			return;
		}

		if ( 'installed' === $card['state'] ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				tugak_suite_action_link(
					wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( (string) $card['file'] ) ), 'activate-plugin_' . $card['file'] ),
					__( 'Activate', 'tugak-image-converter' ),
					'tugak-btn tugak-btn--primary tugak-btn--small'
				);
			}
			// WordPress zmaže len vypnutý plugin. V sieti webov môže byť zapnutý na inom webe, preto tam maže iba správa siete.
			if ( current_user_can( 'delete_plugins' ) && ! $network_blocked && ( ! is_multisite() || is_network_admin() ) ) {
				$delete_url = wp_nonce_url( self_admin_url( 'plugins.php?action=delete-selected&checked[]=' . rawurlencode( (string) $card['file'] ) ), 'bulk-plugins' );
				tugak_suite_action_link( '#' . $dom_id, __( 'Uninstall', 'tugak-image-converter' ), 'tugak-btn tugak-btn--danger tugak-btn--small' );
				tugak_suite_render_confirm_modal( $dom_id, $card, $delete_url );
			}
			return;
		}

		// Neinštalovaný: Install z wp.org (jeden plugin na kliknutie, štandardný WordPress flow
		// s nonce a cap), Pro len odkaz na web rodiny, inak Details.
		if ( '' !== (string) $card['wporg'] && current_user_can( 'install_plugins' ) ) {
			tugak_suite_action_link(
				wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=' . rawurlencode( (string) $card['wporg'] ) ), 'install-plugin_' . $card['wporg'] ),
				__( 'Install from WordPress.org', 'tugak-image-converter' ),
				'tugak-btn tugak-btn--primary tugak-btn--small'
			);
			tugak_suite_action_link(
				'https://wordpress.org/plugins/' . rawurlencode( (string) $card['wporg'] ) . '/',
				__( 'View on WordPress.org', 'tugak-image-converter' ),
				'tugak-btn tugak-btn--small',
				true
			);
			return;
		}
		if ( 'pro' === $card['type'] ) {
			tugak_suite_action_link( (string) $card['pro_url'], __( 'Get Pro', 'tugak-image-converter' ), 'tugak-btn tugak-btn--primary tugak-btn--small', true );
			return;
		}
		tugak_suite_action_link( (string) $card['site'], __( 'Details', 'tugak-image-converter' ), 'tugak-btn tugak-btn--small', true );
	}

	/**
	 * Čo sa pri odinštalovaní stane s údajmi pluginu: 'keep' ostanú, 'delete' zmažú sa, '' nevieme.
	 * Plugin je vypnutý, preto sa číta priamo jeho voľba, rovnako prísne ako v jeho uninstall.php.
	 * Staršie verzie mažú podľa seba, o tých nič netvrdíme.
	 */
	function tugak_suite_data_fate( string $slug, string $version ): string {
		// slug => [ prvá verzia s voľbou, option, kľúč v nej; '' = celá option ].
		$choices = [
			'tugak-image-converter' => [ '2.8.0', 'tugaimco_settings', 'purge' ],
			'tugak-font-converter'  => [ '1.2.0', 'tugfc_settings', 'purge' ],
			'tugak-ticker'          => [ '1.4.0', 'tugtick_delete_data', '' ],
			'tugak-cursor'          => [ '1.1.0', 'tugcurs_delete_data', '' ],
			'tugak-speed'           => [ '1.1.0', 'tugspeed_delete_data', '' ],
			'tugak-safe-svg'        => [ '1.1.0', 'tugsv_delete_data', '' ],
			'tugak-debug-log'       => [ '0.2.0', 'tuglog_delete_data', '' ],
		];
		if ( ! isset( $choices[ $slug ] ) || '' === $version || version_compare( $version, $choices[ $slug ][0], '<' ) ) {
			return '';
		}
		[ , $option, $key ] = $choices[ $slug ];
		$value              = get_option( $option );
		$on                 = '' === $key ? '1' === $value : is_array( $value ) && ! empty( $value[ $key ] );
		return $on ? 'delete' : 'keep';
	}

	/** Potvrdzovací modal pred odkazom na odstránenie (explicitný súhlas, CSS :target). */
	function tugak_suite_render_confirm_modal( string $dom_id, array $card, string $delete_url ): void {
		$fate  = tugak_suite_data_fate( (string) $card['slug'], (string) $card['version'] );
		$sites = '' !== $fate && is_network_admin();
		?>
		<div class="tugak-modal" id="<?php echo esc_attr( $dom_id ); ?>">
			<div class="tugak-modal__box">
				<?php /* translators: %s: plugin name. */ ?>
				<p class="tugak-modal__title"><?php echo esc_html( sprintf( __( 'Uninstall %s?', 'tugak-image-converter' ), (string) $card['name'] ) ); ?></p>
				<?php if ( '' === $fate ) : ?>
					<p class="tugak-modal__text"><?php echo esc_html__( 'The plugin files will be removed from the website. The plugin decides which of its settings and data go with them. WordPress will ask you to confirm once more.', 'tugak-image-converter' ); ?></p>
				<?php else : ?>
					<p class="tugak-modal__text"><strong>
						<?php
						if ( $sites ) {
							echo esc_html__( 'The plugin files will be removed from the whole network. Every site decides by its own choice whether its plugin data goes too.', 'tugak-image-converter' );
						} elseif ( 'delete' === $fate ) {
							echo esc_html__( 'The plugin files will be removed from the website and its data will be deleted for good.', 'tugak-image-converter' );
						} else {
							echo esc_html__( 'The plugin files will be removed from the website. Its data stays and a new installation finds it.', 'tugak-image-converter' );
						}
						?>
					</strong></p>
					<?php if ( $sites || 'keep' === $fate ) : ?>
						<p class="tugak-modal__text"><?php echo esc_html__( 'WordPress will ask you to confirm once more and will write that the data is deleted too. It says so about every plugin that cleans up after itself; the choice in the plugin settings applies.', 'tugak-image-converter' ); ?></p>
					<?php endif; ?>
					<?php if ( ! $sites ) : ?>
						<p class="tugak-modal__text"><?php echo esc_html__( 'To change this, activate the plugin and open the card Plugin data in its settings.', 'tugak-image-converter' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<div class="tugak-actions">
					<?php tugak_suite_action_link( $delete_url, __( 'Continue', 'tugak-image-converter' ), 'tugak-btn tugak-btn--danger' ); ?>
					<?php
					if ( '' !== $fate && ! $sites && current_user_can( 'activate_plugins' ) ) {
						tugak_suite_action_link( wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( (string) $card['file'] ) ), 'activate-plugin_' . $card['file'] ), __( 'Activate', 'tugak-image-converter' ), 'tugak-btn' );
					}
					tugak_suite_action_link( '#tugak-cards', __( 'Cancel', 'tugak-image-converter' ), 'tugak-btn' );
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/** Vyescapovaný odkaz-tlačidlo; nová karta len pre externé ciele. */
	function tugak_suite_action_link( string $href, string $label, string $class = 'tugak-btn tugak-btn--small', bool $new_tab = false ): void {
		echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $href ) . '"'
			. ( $new_tab ? ' target="_blank" rel="noopener noreferrer"' : '' )
			. '>' . esc_html( $label ) . '</a>';
	}
}
