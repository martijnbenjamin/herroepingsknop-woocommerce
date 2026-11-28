<?php
/**
 * 072DESIGN Herroepingsfunctie — hoofdklasse.
 *
 * Verantwoordelijk voor:
 *  - Routing van /herroeping/ (pretty + ?herroeping=1 fallback).
 *  - Twee-staps formulier: invullen -> bevestigen -> verwerken. De verwerking
 *    gebeurt één keer in handle_submit(), vóór het renderen, en eindigt met
 *    een redirect. Verversen of dubbel renderen verwerkt dus niets opnieuw.
 *  - Vastleggen van de herroeping incl. tijdstip (CPT herroeping_log).
 *  - Ontvangstbevestiging naar consument (duurzame gegevensdrager) + melding naar eigenaar.
 *  - Footer-auto-injectie + shortcode [herroepingsknop].
 *  - Instellingenpagina onder Instellingen -> Herroepingsfunctie.
 *  - Beheerlijst met de volledige verklaring en de uitkomst van de bevestigingsmail.
 *  - Rem op het aantal verzendingen per verbinding en per e-mailadres.
 *  - WooCommerce: knop "Herroepen" per bestelling in Mijn account, met een
 *    vooringevuld formulier voor de ingelogde klant.
 *  - Blokken voor de blokeditor: herroepingsformulier en herroepingsknop.
 *  - Eerste installatie: een conceptpagina met het formulier klaarzetten en een
 *    melding in het beheer tot de pagina is gepubliceerd en de link is geplaatst.
 *  - Privacytools van WordPress: exporteren en wissen van persoonsgegevens uit
 *    herroepingen, en een tekstvoorstel voor het privacybeleid.
 *  - Taalvariaties (nl/en) via een ingebouwde strings-dictionary; per site instelbaar,
 *    default afgeleid van de WP-locale. Alle klantgerichte teksten lopen via t().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class D072_Herroeping {

	const OPTION   = 'd072_herr_options';
	const CPT      = 'herroeping_log';
	const QUERYVAR = 'herroeping';
	const NONCE    = 'd072_herr_nonce';
	const DONEVAR  = 'd072_klaar';
	const SETUP    = 'd072_herr_setup';

	/** Maximale lengte per invoerveld. */
	const MAXLEN = array(
		'naam'        => 100,
		'email'       => 254,
		'bestelnr'    => 100,
		'besteldatum' => 40,
		'reden'       => 1000,
	);

	private static $instance = null;

	/** Foutmelding uit handle_submit(), te tonen bij het renderen van het formulier. */
	private $submit_error = null;

	/** Token van het bevestigscherm; één per request, ook als de shortcode vaker rendert. */
	private $token = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_cpt' ) );
		add_action( 'init', array( $this, 'maybe_setup' ) ); // vóór register_rewrite: leest d072_herr_flushed.
		add_action( 'init', array( $this, 'register_rewrite' ) );
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'handle_submit' ), 5 );
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );

		add_action( 'wp_footer', array( $this, 'footer_button' ) );
		add_action( 'wp_head', array( $this, 'noindex_form_page' ) );
		add_shortcode( 'herroepingsknop', array( $this, 'shortcode_button' ) );
		add_shortcode( 'herroepingsformulier', array( $this, 'shortcode_formulier' ) );

		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'account_order_action' ), 10, 2 );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'settings_page' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
			add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
			add_action( 'admin_notices', array( $this, 'setup_notice' ) );
			add_action( 'admin_post_d072_herr_setup', array( $this, 'setup_action' ) );
			add_filter( 'manage_' . self::CPT . '_posts_columns', array( $this, 'admin_columns' ) );
			add_action( 'manage_' . self::CPT . '_posts_custom_column', array( $this, 'admin_column' ), 10, 2 );
		}
	}

	/* ---------------------------------------------------------------------
	 * Taal / strings-dictionary
	 * ------------------------------------------------------------------- */

	/** Ondersteunde talen. Uitbreiden = een blok toevoegen aan dict(). */
	public function languages() {
		return array(
			'nl' => 'Nederlands',
			'en' => 'English',
		);
	}

	/** Default-taal, afgeleid van de WP-locale (en_* -> en, anders nl). */
	public function default_lang() {
		return ( 0 === strpos( (string) get_locale(), 'en' ) ) ? 'en' : 'nl';
	}

	/** Effectieve taal: instelling als geldig, anders locale-default. */
	public function lang() {
		$saved = get_option( self::OPTION, array() );
		$l     = is_array( $saved ) && isset( $saved['taal'] ) ? $saved['taal'] : '';
		return array_key_exists( $l, $this->languages() ) ? $l : $this->default_lang();
	}

	/**
	 * Volledige strings-dictionary per taal. Bevat óók de default-waarden voor
	 * de instelbare velden (footer_label_default, intro_default) zodat een
	 * verse install in de juiste taal opstart.
	 */
	private function dict( $lang ) {
		$all = array(
			'nl' => array(
				'footer_label_default' => 'Overeenkomst herroepen',
				'intro_default'        => 'Heb je online een bestelling geplaatst en wil je daar binnen de bedenktijd van afzien? Vul dit formulier in om je aankoop te herroepen. Je ontvangt direct een bevestiging per e-mail.',
				'cpt_name'             => 'Herroepingen',
				'cpt_singular'         => 'Herroeping',
				'cpt_menu'             => 'Herroepingen',
				'page_title'           => 'Herroepen — %s',
				'form_h1'              => 'Bestelling herroepen',
				'errors_header'        => 'Controleer het volgende:',
				'generic_error'        => 'Er ging iets mis. Probeer het opnieuw.',
				'label_naam'           => 'Naam',
				'label_email'          => 'E-mailadres',
				'hint_email'           => 'Hierop ontvang je de bevestiging.',
				'label_bestelnr'       => 'Bestelnummer of omschrijving van de bestelling',
				'label_besteldatum'    => 'Besteldatum',
				'hint_besteldatum'     => 'Optioneel. Bijvoorbeeld 12-06-2026.',
				'label_reden'          => 'Reden (optioneel)',
				'hint_reden'           => 'Je hoeft geen reden op te geven.',
				'btn_next'             => 'Verder naar bevestigen',
				'honeypot'             => 'Laat dit veld leeg',
				'confirm_h1'           => 'Controleer en bevestig',
				'confirm_lede'         => 'Klopt dit? Bevestig hieronder om je herroeping definitief in te dienen. Je ontvangt direct een bevestiging per e-mail.',
				'btn_back'             => 'Terug',
				'btn_confirm'          => 'Herroeping bevestigen',
				'done_h1'              => 'Je herroeping is ontvangen',
				'done_msg'             => 'We hebben je herroeping geregistreerd op %1$s. Er is een bevestiging gestuurd naar %2$s.',
				'back_to_site'         => '&larr; Terug naar de website',
				'err_naam'             => 'Vul je naam in.',
				'err_email'            => 'Vul een geldig e-mailadres in.',
				'err_bestelnr'         => 'Vul je bestelnummer of een omschrijving van de bestelling in.',
				'th_naam'              => 'Naam',
				'th_email'             => 'E-mailadres',
				'th_bestelling'        => 'Bestelling',
				'th_besteldatum'       => 'Besteldatum',
				'th_reden'             => 'Reden',
				'th_tijdstip'          => 'Tijdstip verklaring',
				'date_long'            => 'd-m-Y \o\m H:i',
				'date_short'           => 'd-m-Y H:i',
				'mail_c_title'         => 'Bevestiging van je herroeping',
				'mail_c_greeting'      => 'Beste %s,',
				'mail_c_intro'         => 'We hebben je herroeping ontvangen. Hiermee bevestig je dat je de overeenkomst voor de onderstaande bestelling wilt ontbinden binnen de wettelijke bedenktijd.',
				'mail_c_keep'          => 'Bewaar deze e-mail als bevestiging. We nemen contact met je op over de afhandeling en eventuele terugbetaling.',
				'mail_c_regards'       => 'Met vriendelijke groet,',
				'mail_c_subject'       => 'Bevestiging van je herroeping - %s',
				'mail_o_title'         => 'Nieuwe herroeping ontvangen',
				'mail_o_intro'         => 'Er is een herroeping ingediend via de herroepingsfunctie.',
				'mail_o_wc'            => 'Gekoppelde WooCommerce-bestelling:',
				'mail_o_dashboard'     => 'Bekijk in het dashboard',
				'mail_o_subject'       => 'Nieuwe herroeping: %s',
				'rec_title'            => 'Herroeping %1$s - %2$s',
				'rec_no_nr'            => '(geen nr)',
				'rec_naam'             => 'Naam',
				'rec_email'            => 'E-mail',
				'rec_bestelnr'         => 'Bestelnummer / omschrijving',
				'rec_besteldatum'      => 'Besteldatum (opgegeven)',
				'rec_reden'            => 'Reden',
				'rec_tijdstip'         => 'Tijdstip verklaring',
				'rec_order'            => 'Gekoppelde bestelling',
				'err_expired'          => 'Je bevestiging is verlopen. Controleer je gegevens en bevestig opnieuw.',
				'err_rate'             => 'Er zijn kort na elkaar te veel herroepingen ingediend vanaf deze verbinding of met dit e-mailadres. Probeer het over een uur opnieuw of neem rechtstreeks contact op met %s.',
				'done_msg_nomail'      => 'We hebben je herroeping geregistreerd op %1$s. De bevestiging per e-mail naar %2$s kon niet worden verstuurd. Bewaar deze pagina als bewijs, bijvoorbeeld als schermafbeelding of afdruk, en neem contact op met %3$s.',
				'done_expired'         => 'Deze bevestigingspagina is verlopen. Heb je je herroeping bevestigd, dan staat de ontvangstbevestiging in je e-mail.',
				'mail_o_nomail'        => 'Let op: de bevestigingsmail aan de klant kon niet worden verstuurd. Stuur de klant zelf een bevestiging met de gegevens hieronder.',
				'mail_o_order'         => 'Open de bestelling',
				'order_note'           => 'Herroeping ontvangen via het herroepingsformulier op %s.',
				'col_statement'        => 'Verklaring',
				'col_mail'             => 'Bevestigingsmail',
				'mail_sent'            => 'Verstuurd',
				'mail_failed'          => 'Niet verstuurd',
				'mail_unknown'         => 'Onbekend',
				'account_btn'          => 'Herroepen',
				'page_default_title'   => 'Overeenkomst herroepen',
				'page_default_slug'    => 'herroepen',
				'block_form_title'     => 'Herroepingsformulier',
				'block_form_desc'      => 'Het formulier waarmee een klant zijn bestelling herroept.',
				'block_form_hint'      => 'Op de site staat hier het herroepingsformulier. Kies deze pagina daarna bij Instellingen, Herroepingsfunctie, zodat knop en link ernaartoe wijzen.',
				'block_btn_title'      => 'Herroepingsknop',
				'block_btn_desc'       => 'Knop of link naar het herroepingsformulier.',
				'block_label'          => 'Tekst',
				'block_label_help'     => 'Leeg laten gebruikt de tekst uit de instellingen.',
				'block_style'          => 'Weergave',
				'block_style_button'   => 'Knop',
				'block_style_link'     => 'Link',
				'privacy_retained'     => '%s is bewaard als vastlegging van de verklaring.',
				'privacy_policy'       => 'Als je het herroepingsformulier invult, leggen we je naam, je e-mailadres, het bestelnummer of de omschrijving van de bestelling, de besteldatum, de reden die je opgeeft en het tijdstip van je verklaring vast. Dat doen we om je herroeping te verwerken en om te kunnen aantonen wanneer je die hebt gedaan. Je ontvangt een bevestiging per e-mail en wij krijgen een melding met dezelfde gegevens. Om misbruik van het formulier te beperken bewaren we een uur lang een hash van je IP-adres en van je e-mailadres.',
			),
			'en' => array(
				'footer_label_default' => 'Withdraw your order',
				'intro_default'        => 'Did you place an order online and would you like to cancel it within the cooling-off period? Fill in this form to withdraw your purchase. You will receive a confirmation by email right away.',
				'cpt_name'             => 'Withdrawals',
				'cpt_singular'         => 'Withdrawal',
				'cpt_menu'             => 'Withdrawals',
				'page_title'           => 'Withdraw — %s',
				'form_h1'              => 'Withdraw your order',
				'errors_header'        => 'Please check the following:',
				'generic_error'        => 'Something went wrong. Please try again.',
				'label_naam'           => 'Name',
				'label_email'          => 'Email address',
				'hint_email'           => 'The confirmation will be sent here.',
				'label_bestelnr'       => 'Order number or description of the order',
				'label_besteldatum'    => 'Order date',
				'hint_besteldatum'     => 'Optional. For example 12-06-2026.',
				'label_reden'          => 'Reason (optional)',
				'hint_reden'           => 'You are not required to give a reason.',
				'btn_next'             => 'Continue to confirmation',
				'honeypot'             => 'Leave this field empty',
				'confirm_h1'           => 'Review and confirm',
				'confirm_lede'         => 'Is this correct? Confirm below to submit your withdrawal. You will receive a confirmation by email right away.',
				'btn_back'             => 'Back',
				'btn_confirm'          => 'Confirm withdrawal',
				'done_h1'              => 'Your withdrawal has been received',
				'done_msg'             => 'We registered your withdrawal on %1$s. A confirmation has been sent to %2$s.',
				'back_to_site'         => '&larr; Back to the website',
				'err_naam'             => 'Please enter your name.',
				'err_email'            => 'Please enter a valid email address.',
				'err_bestelnr'         => 'Please enter your order number or a description of the order.',
				'th_naam'              => 'Name',
				'th_email'             => 'Email address',
				'th_bestelling'        => 'Order',
				'th_besteldatum'       => 'Order date',
				'th_reden'             => 'Reason',
				'th_tijdstip'          => 'Time of declaration',
				'date_long'            => 'd-m-Y \a\t H:i',
				'date_short'           => 'd-m-Y H:i',
				'mail_c_title'         => 'Confirmation of your withdrawal',
				'mail_c_greeting'      => 'Dear %s,',
				'mail_c_intro'         => 'We have received your withdrawal. With this you confirm that you wish to cancel the contract for the order below within the statutory cooling-off period.',
				'mail_c_keep'          => 'Please keep this email as confirmation. We will contact you about the processing and any refund.',
				'mail_c_regards'       => 'Kind regards,',
				'mail_c_subject'       => 'Confirmation of your withdrawal - %s',
				'mail_o_title'         => 'New withdrawal received',
				'mail_o_intro'         => 'A withdrawal has been submitted through the withdrawal form.',
				'mail_o_wc'            => 'Linked WooCommerce order:',
				'mail_o_dashboard'     => 'View in the dashboard',
				'mail_o_subject'       => 'New withdrawal: %s',
				'rec_title'            => 'Withdrawal %1$s - %2$s',
				'rec_no_nr'            => '(no number)',
				'rec_naam'             => 'Name',
				'rec_email'            => 'Email',
				'rec_bestelnr'         => 'Order number / description',
				'rec_besteldatum'      => 'Order date (as given)',
				'rec_reden'            => 'Reason',
				'rec_tijdstip'         => 'Time of declaration',
				'rec_order'            => 'Linked order',
				'err_expired'          => 'Your confirmation has expired. Please check your details and confirm again.',
				'err_rate'             => 'Too many withdrawals were submitted in a short time from this connection or with this email address. Please try again in an hour or contact %s directly.',
				'done_msg_nomail'      => 'We registered your withdrawal on %1$s. The confirmation email to %2$s could not be sent. Please keep this page as proof, for example as a screenshot or printout, and contact %3$s.',
				'done_expired'         => 'This confirmation page has expired. If you confirmed your withdrawal, the acknowledgement of receipt is in your email.',
				'mail_o_nomail'        => 'Please note: the confirmation email to the customer could not be sent. Send the customer a confirmation yourself, using the details below.',
				'mail_o_order'         => 'Open the order',
				'order_note'           => 'Withdrawal received through the withdrawal form on %s.',
				'col_statement'        => 'Declaration',
				'col_mail'             => 'Confirmation email',
				'mail_sent'            => 'Sent',
				'mail_failed'          => 'Not sent',
				'mail_unknown'         => 'Unknown',
				'account_btn'          => 'Withdraw',
				'page_default_title'   => 'Withdraw from contract',
				'page_default_slug'    => 'withdraw',
				'block_form_title'     => 'Withdrawal form',
				'block_form_desc'      => 'The form a customer uses to withdraw from an order.',
				'block_form_hint'      => 'The withdrawal form is shown here on the site. Then select this page under Settings, Herroepingsfunctie, so the button and link point to it.',
				'block_btn_title'      => 'Withdrawal button',
				'block_btn_desc'       => 'Button or link to the withdrawal form.',
				'block_label'          => 'Text',
				'block_label_help'     => 'Leave empty to use the text from the settings.',
				'block_style'          => 'Display',
				'block_style_button'   => 'Button',
				'block_style_link'     => 'Link',
				'privacy_retained'     => '%s has been retained as a record of the declaration.',
				'privacy_policy'       => 'When you fill in the withdrawal form, we record your name, your email address, the order number or description of the order, the order date, the reason you give and the time of your declaration. We do this to process your withdrawal and to be able to show when you made it. You receive a confirmation by email and we receive a notification with the same details. To limit abuse of the form, we keep a hash of your IP address and of your email address for one hour.',
			),
		);
		return isset( $all[ $lang ] ) ? $all[ $lang ] : $all['nl'];
	}

	/**
	 * Vertaalde string in de effectieve taal. Extra argumenten worden via
	 * vsprintf ingevuld (gebruik %s / %1$s in de dictionary-waarde).
	 */
	public function t( $key ) {
		$d = $this->dict( $this->lang() );
		$s = isset( $d[ $key ] ) ? $d[ $key ] : $key;
		$args = array_slice( func_get_args(), 1 );
		return $args ? vsprintf( $s, $args ) : $s;
	}

	/* ---------------------------------------------------------------------
	 * Config
	 * ------------------------------------------------------------------- */

	public function defaults() {
		$woo_from = get_option( 'woocommerce_email_from_address' );
		$owner    = $woo_from ? $woo_from : get_option( 'admin_email' );
		$woo_name = get_option( 'woocommerce_email_from_name' );
		$dl       = $this->default_lang();
		$dict     = $this->dict( $dl );

		return array(
			'taal'            => $dl,
			'shopnaam'        => get_bloginfo( 'name' ),
			'eigenaar_email'  => $owner,
			'afzender_naam'   => $woo_name ? $woo_name : get_bloginfo( 'name' ),
			'afzender_email'  => $owner,
			'accent'          => '#1a1a1a',
			'logo_url'        => '',
			'pagina_id'       => 0,
			// Standaard uit: de link hoort in het menu of de footer van het thema.
			// Installaties van vóór 1.5.0 houden hun link, zie maybe_setup().
			'footer_injectie' => 0,
			'account_dagen'   => 30,
			'wis_op_verzoek'  => 0,
			'footer_label'    => $dict['footer_label_default'],
			'intro_tekst'     => $dict['intro_default'],
		);
	}

	/**
	 * Accentkleur (huisstijl per klant). Valt terug op een neutrale donkere
	 * default als de waarde leeg of ongeldig is.
	 */
	public function accent() {
		$c = sanitize_hex_color( $this->opt( 'accent' ) );
		return $c ? $c : '#1a1a1a';
	}

	/**
	 * Leesbare tekstkleur (zwart of wit) op een gegeven achtergrondkleur,
	 * bepaald via relatieve helderheid. Zo werkt elke accentkleur.
	 */
	public function ink_on( $hex ) {
		$hex = ltrim( sanitize_hex_color( $hex ) ? $hex : '#1a1a1a', '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$r = hexdec( substr( $hex, 0, 2 ) );
		$g = hexdec( substr( $hex, 2, 2 ) );
		$b = hexdec( substr( $hex, 4, 2 ) );
		// Perceptuele helderheid (0-255).
		$lum = ( 0.299 * $r + 0.587 * $g + 0.114 * $b );
		return $lum > 150 ? '#1a1a1a' : '#ffffff';
	}

	public function logo_html( $max_h = 40 ) {
		$url = esc_url( $this->opt( 'logo_url' ) );
		if ( ! $url ) {
			return '';
		}
		return '<img src="' . $url . '" alt="' . esc_attr( $this->opt( 'shopnaam' ) ) . '" style="max-height:' . (int) $max_h . 'px;width:auto;display:block;">';
	}

	public function options() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $this->defaults() );
	}

	public function opt( $key ) {
		$o = $this->options();
		return isset( $o[ $key ] ) ? $o[ $key ] : '';
	}

	/** Virtuele route — werkt altijd, ook zonder gekozen pagina. */
	public function form_url() {
		return home_url( '/herroeping/' );
	}

	/**
	 * URL waar knop/footer naartoe wijzen. Is er een herroep-pagina gekozen
	 * (met [herroepingsformulier] erop), dan die; anders de virtuele route.
	 */
	public function form_target_url() {
		$pid = (int) $this->opt( 'pagina_id' );
		if ( $pid > 0 && 'publish' === get_post_status( $pid ) ) {
			$url = get_permalink( $pid );
			if ( $url ) {
				return $url;
			}
		}
		return $this->form_url();
	}

	/** Houd de gekozen herroep-pagina uit de zoekresultaten. */
	public function noindex_form_page() {
		$pid = (int) $this->opt( 'pagina_id' );
		if ( $pid && is_page( $pid ) ) {
			echo '<meta name="robots" content="noindex,nofollow">' . "\n";
		}
	}

	/* ---------------------------------------------------------------------
	 * Logging (CPT met tijdstip — wettelijke eis)
	 * ------------------------------------------------------------------- */

	public function register_cpt() {
		register_post_type(
			self::CPT,
			array(
				'labels'          => array(
					'name'          => $this->t( 'cpt_name' ),
					'singular_name' => $this->t( 'cpt_singular' ),
					'menu_name'     => $this->t( 'cpt_menu' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'menu_icon'       => 'dashicons-undo',
				'menu_position'   => 56,
				'capability_type' => 'post',
				// Een herroeping is een vastgelegde verklaring: in het beheer te lezen
				// en te verwijderen, niet aan te maken of te bewerken.
				'capabilities'    => array(
					'create_posts'         => 'do_not_allow',
					'edit_others_posts'    => 'do_not_allow',
					'edit_private_posts'   => 'do_not_allow',
					'edit_published_posts' => 'do_not_allow',
				),
				'map_meta_cap'    => true,
				'supports'        => array( 'title' ),
				'has_archive'     => false,
				'rewrite'         => false,
				'show_in_rest'    => false,
			)
		);
	}

	/**
	 * Beheerlijst: de volledige verklaring en de uitkomst van de bevestigingsmail
	 * als kolommen. Een herroeping is niet te openen of te bewerken, dus alles wat
	 * de winkel moet kunnen zien staat hier.
	 */
	public function admin_columns( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['d072_verklaring'] = $this->t( 'col_statement' );
				$out['d072_mail']       = $this->t( 'col_mail' );
			}
		}
		return $out;
	}

	public function admin_column( $column, $post_id ) {
		if ( 'd072_verklaring' === $column ) {
			$post = get_post( $post_id );
			echo $post ? nl2br( esc_html( trim( $post->post_content ) ) ) : '';
		}
		if ( 'd072_mail' === $column ) {
			$status = get_post_meta( $post_id, '_d072_mail_klant', true );
			if ( 'ok' === $status ) {
				echo esc_html( $this->t( 'mail_sent' ) );
			} elseif ( 'mislukt' === $status ) {
				echo '<strong style="color:#b32d2e;">' . esc_html( $this->t( 'mail_failed' ) ) . '</strong>';
			} else {
				// Herroepingen van vóór versie 1.4.0 hebben deze uitkomst niet.
				echo esc_html( $this->t( 'mail_unknown' ) );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Routing
	 * ------------------------------------------------------------------- */

	public function register_rewrite() {
		add_rewrite_rule( '^herroeping/?$', 'index.php?' . self::QUERYVAR . '=1', 'top' );

		// Eenmalig flushen wanneer de versie wijzigt (mu-plugin heeft geen activation hook).
		if ( get_option( 'd072_herr_flushed' ) !== D072_HERR_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'd072_herr_flushed', D072_HERR_VERSION );
		}
	}

	public function register_query_var( $vars ) {
		$vars[] = self::QUERYVAR;
		return $vars;
	}

	private function is_request() {
		// Pretty permalink of querystring-fallback (werkt altijd, ook zonder flush).
		return ( get_query_var( self::QUERYVAR ) || isset( $_GET[ self::QUERYVAR ] ) );
	}

	public function maybe_render() {
		if ( ! $this->is_request() ) {
			return;
		}
		// Virtuele route: zelfde flow, maar in een eigen pagina-shell.
		$this->render_page( $this->flow_html( $this->form_url() ) );
		exit;
	}

	/**
	 * Verwerkt de definitieve verzending (stap 'verwerk'), één keer per request en
	 * vóór het renderen. Daarna volgt een redirect naar de bevestigingspagina, zodat
	 * verversen niets opnieuw verstuurt en een shortcode die vaker rendert niets
	 * dubbel verwerkt.
	 *
	 * De gegevens komen uit het bevestigscherm (transient op token), niet uit de
	 * POST: wat de klant heeft gecontroleerd, is wat wordt vastgelegd. Zonder geldig
	 * token van het bevestigscherm wordt er niets verwerkt.
	 */
	public function handle_submit() {
		$step = isset( $_POST['d072_step'] ) ? sanitize_text_field( wp_unslash( $_POST['d072_step'] ) ) : '';

		// Antwoorden op een verzending en de bevestigingspagina horen niet in een paginacache.
		if ( '' !== $step || isset( $_GET[ self::DONEVAR ] ) || isset( $_GET['d072_order'] ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}

		if ( 'verwerk' !== $step ) {
			return;
		}

		if ( $this->is_bot() || ! $this->check_nonce() ) {
			$this->submit_error = $this->t( 'generic_error' );
			return;
		}

		$token = isset( $_POST['d072_token'] ) ? $this->clean_token( wp_unslash( $_POST['d072_token'] ) ) : '';
		if ( '' === $token ) {
			$this->submit_error = $this->t( 'err_expired' );
			return;
		}

		// Al verwerkt (dubbele klik, terug-knop): alleen de bevestiging tonen.
		if ( false !== get_transient( 'd072_d_' . $token ) ) {
			$this->redirect_done( $token );
		}

		$in = get_transient( 'd072_p_' . $token );
		if ( ! is_array( $in ) || $this->validate( $in ) ) {
			$this->submit_error = $this->t( 'err_expired' );
			return;
		}

		if ( $this->rate_limited( $in ) ) {
			$this->submit_error = $this->t( 'err_rate', $this->opt( 'shopnaam' ) );
			return;
		}

		// Het token is eenmalig. Lukt het weghalen niet, dan is een gelijktijdig
		// verzoek er al mee bezig.
		if ( ! delete_transient( 'd072_p_' . $token ) ) {
			$this->redirect_done( $token );
		}

		$tijdstip = current_time( 'mysql' );
		$order    = $this->find_order( $in );
		$id       = $this->record( $in, $tijdstip, $order );
		$mail_ok  = $this->mail_consument( $in, $tijdstip );
		$owner_ok = $this->mail_eigenaar( $in, $tijdstip, $id, $order, $mail_ok );

		if ( $id && ! is_wp_error( $id ) ) {
			update_post_meta( $id, '_d072_mail_klant', $mail_ok ? 'ok' : 'mislukt' );
			update_post_meta( $id, '_d072_mail_eigenaar', $owner_ok ? 'ok' : 'mislukt' );
		}
		if ( $order ) {
			$order->add_order_note( $this->t( 'order_note', mysql2date( $this->t( 'date_long' ), $tijdstip ) ) );
		}
		$this->rate_count( $in );

		set_transient(
			'd072_d_' . $token,
			array(
				'in'       => $in,
				'tijdstip' => $tijdstip,
				'mail_ok'  => $mail_ok ? 1 : 0,
			),
			30 * MINUTE_IN_SECONDS
		);

		$this->redirect_done( $token );
	}

	/** Stuurt door naar de bevestigingspagina: dezelfde URL, met het token erbij. */
	private function redirect_done( $token ) {
		wp_safe_redirect( esc_url_raw( add_query_arg( self::DONEVAR, $token ) ), 303 );
		exit;
	}

	private function clean_token( $value ) {
		return is_string( $value ) ? substr( preg_replace( '/[^A-Za-z0-9]/', '', $value ), 0, 40 ) : '';
	}

	/**
	 * Geeft het token van het bevestigscherm uit en legt de gecontroleerde invoer
	 * een uur vast. Eén token per request, ook als de shortcode vaker rendert.
	 */
	private function issue_token( $in ) {
		if ( null === $this->token ) {
			$this->token = wp_generate_password( 24, false );
			set_transient( 'd072_p_' . $this->token, $in, HOUR_IN_SECONDS );
		}
		return $this->token;
	}

	/**
	 * Kern van de twee-staps-flow. Bepaalt wat er getoond wordt (formulier /
	 * bevestiging / klaar) en geeft de inner-HTML terug. Verwerkt zelf niets:
	 * dat doet handle_submit(). Gedeeld door de virtuele route en de
	 * [herroepingsformulier]-shortcode; $action is de URL waar het formulier
	 * naartoe post (route of pagina).
	 */
	private function flow_html( $action ) {
		if ( isset( $_GET[ self::DONEVAR ] ) ) {
			$token = $this->clean_token( wp_unslash( $_GET[ self::DONEVAR ] ) );
			$done  = '' !== $token ? get_transient( 'd072_d_' . $token ) : false;
			if ( is_array( $done ) && isset( $done['in'], $done['tijdstip'] ) ) {
				return $this->view_done( $done['in'], $done['tijdstip'], ! empty( $done['mail_ok'] ) );
			}
			return $this->view_expired( $action );
		}

		$step = isset( $_POST['d072_step'] ) ? sanitize_text_field( wp_unslash( $_POST['d072_step'] ) ) : '';

		if ( '' === $step ) {
			return $this->view_form( array(), $this->prefill_from_order(), $action );
		}

		// Afgewezen door handle_submit(): formulier opnieuw, met de reden.
		if ( null !== $this->submit_error ) {
			return $this->view_form( array( $this->submit_error ), $this->collect_input(), $action );
		}

		// Vervolgstappen vereisen een geldige nonce + lege honeypot.
		if ( $this->is_bot() || ! $this->check_nonce() ) {
			return $this->view_form( array( $this->t( 'generic_error' ) ), $this->collect_input(), $action );
		}

		$in     = $this->collect_input();
		$errors = $this->validate( $in );
		if ( $errors ) {
			return $this->view_form( $errors, $in, $action );
		}

		if ( 'bevestig' !== $step ) {
			// 'verwerk' hoort hier niet te komen: handle_submit() handelt die af.
			return $this->view_form( array( $this->t( 'generic_error' ) ), $in, $action );
		}

		return $this->view_confirm( $in, $action );
	}

	/* ---------------------------------------------------------------------
	 * Stap 1 -> 2: invoer valideren, bevestigingsscherm tonen
	 * ------------------------------------------------------------------- */

	/** Kapt een waarde af op de maximale lengte van het veld. */
	private function clip( $value, $field ) {
		$max = self::MAXLEN[ $field ];
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	private function collect_input() {
		$reden = isset( $_POST['reden'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reden'] ) ) : '';
		$reden = str_replace( array( "\r\n", "\r" ), "\n", $reden );

		return array(
			'naam'        => $this->clip( isset( $_POST['naam'] ) ? sanitize_text_field( wp_unslash( $_POST['naam'] ) ) : '', 'naam' ),
			'email'       => $this->clip( isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '', 'email' ),
			'bestelnr'    => $this->clip( isset( $_POST['bestelnr'] ) ? sanitize_text_field( wp_unslash( $_POST['bestelnr'] ) ) : '', 'bestelnr' ),
			'besteldatum' => $this->clip( isset( $_POST['besteldatum'] ) ? sanitize_text_field( wp_unslash( $_POST['besteldatum'] ) ) : '', 'besteldatum' ),
			'reden'       => $this->clip( $reden, 'reden' ),
			// Alleen gezet als de ingelogde klant vanuit Mijn account komt en de bestelling van hem is.
			'order_id'    => $this->owned_order( isset( $_POST['d072_order'] ) ? absint( wp_unslash( $_POST['d072_order'] ) ) : 0 ) ? absint( wp_unslash( $_POST['d072_order'] ) ) : 0,
		);
	}

	private function validate( $in ) {
		$in     = wp_parse_args(
			$in,
			array( 'naam' => '', 'email' => '', 'bestelnr' => '', 'besteldatum' => '', 'reden' => '', 'order_id' => 0 )
		);
		$errors = array();
		if ( '' === $in['naam'] ) {
			$errors[] = $this->t( 'err_naam' );
		}
		if ( '' === $in['email'] || ! is_email( $in['email'] ) ) {
			$errors[] = $this->t( 'err_email' );
		}
		if ( '' === $in['bestelnr'] ) {
			$errors[] = $this->t( 'err_bestelnr' );
		}
		return $errors;
	}

	private function check_nonce() {
		return isset( $_POST[ self::NONCE ] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE );
	}

	private function is_bot() {
		// Honeypot: dit veld hoort leeg te zijn.
		return ! empty( $_POST['website'] );
	}

	/* ---------------------------------------------------------------------
	 * Rem op het aantal verzendingen
	 *
	 * Het formulier stuurt mail naar een adres dat de bezoeker zelf opgeeft.
	 * Zonder rem is dat een open mailroute. Telt per verbinding en per
	 * e-mailadres, over een uur; aan te passen met de filters
	 * d072_herr_max_per_ip en d072_herr_max_per_email (0 = geen grens).
	 * ------------------------------------------------------------------- */

	private function rate_keys( $in ) {
		$keys = array();
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' !== $ip ) {
			$keys[ 'd072_rl_i_' . md5( wp_salt() . $ip ) ] = (int) apply_filters( 'd072_herr_max_per_ip', 10 );
		}
		$keys[ 'd072_rl_e_' . md5( wp_salt() . strtolower( $in['email'] ) ) ] = (int) apply_filters( 'd072_herr_max_per_email', 5 );
		return $keys;
	}

	private function rate_limited( $in ) {
		foreach ( $this->rate_keys( $in ) as $key => $max ) {
			if ( $max > 0 && (int) get_transient( $key ) >= $max ) {
				return true;
			}
		}
		return false;
	}

	private function rate_count( $in ) {
		foreach ( $this->rate_keys( $in ) as $key => $max ) {
			set_transient( $key, (int) get_transient( $key ) + 1, HOUR_IN_SECONDS );
		}
	}

	/* ---------------------------------------------------------------------
	 * Vastleggen (CPT met tijdstip)
	 * ------------------------------------------------------------------- */

	private function record( $in, $tijdstip, $order = null ) {
		$title = $this->t( 'rec_title', $in['bestelnr'] ? $in['bestelnr'] : $this->t( 'rec_no_nr' ), $in['naam'] );

		// De volledige verklaring staat in de inhoud; het beheer toont die in de lijst.
		$content  = $this->t( 'rec_naam' ) . ": {$in['naam']}\n";
		$content .= $this->t( 'rec_email' ) . ": {$in['email']}\n";
		$content .= $this->t( 'rec_bestelnr' ) . ": {$in['bestelnr']}\n";
		$content .= $this->t( 'rec_besteldatum' ) . ": {$in['besteldatum']}\n";
		$content .= $this->t( 'rec_reden' ) . ": {$in['reden']}\n";
		$content .= $this->t( 'rec_tijdstip' ) . ": {$tijdstip}\n";
		if ( $order ) {
			$content .= $this->t( 'rec_order' ) . ': #' . $order->get_id() . "\n";
		}

		$id = wp_insert_post(
			array(
				'post_type'    => self::CPT,
				'post_status'  => 'private',
				'post_title'   => $title,
				'post_content' => $content,
				'post_date'    => $tijdstip,
			),
			true
		);

		if ( ! is_wp_error( $id ) ) {
			update_post_meta( $id, '_d072_naam', $in['naam'] );
			update_post_meta( $id, '_d072_email', $in['email'] );
			update_post_meta( $id, '_d072_bestelnr', $in['bestelnr'] );
			update_post_meta( $id, '_d072_tijdstip', $tijdstip );
			if ( $order ) {
				update_post_meta( $id, '_d072_order_id', $order->get_id() );
			}
		}

		return $id;
	}

	/* ---------------------------------------------------------------------
	 * Mails
	 * ------------------------------------------------------------------- */

	private function mail_headers() {
		$naam  = $this->opt( 'afzender_naam' );
		$email = $this->opt( 'afzender_email' );
		return array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $naam, $email ),
		);
	}

	/**
	 * Ontvangstbevestiging naar de klant.
	 *
	 * @return bool Of de mail is aangenomen voor verzending. De uitkomst komt op het
	 *              bedankscherm, in de melding aan de eigenaar en bij de herroeping in het beheer.
	 */
	private function mail_consument( $in, $tijdstip ) {
		$shop = $this->opt( 'shopnaam' );
		$body = $this->email_wrap(
			$this->t( 'mail_c_title' ),
			'<p style="margin:0 0 14px;">' . sprintf( esc_html( $this->t( 'mail_c_greeting' ) ), esc_html( $in['naam'] ) ) . '</p>'
			. '<p style="margin:0 0 14px;">' . esc_html( $this->t( 'mail_c_intro' ) ) . '</p>'
			. $this->detail_table( $in, $tijdstip )
			. '<p style="margin:14px 0 0;">' . esc_html( $this->t( 'mail_c_keep' ) ) . '</p>'
			. '<p style="margin:14px 0 0;">' . esc_html( $this->t( 'mail_c_regards' ) ) . '<br>' . esc_html( $shop ) . '</p>'
		);

		return (bool) wp_mail(
			$in['email'],
			$this->t( 'mail_c_subject', $shop ),
			$body,
			$this->mail_headers()
		);
	}

	/**
	 * Melding naar de eigenaar.
	 *
	 * @return bool Of de mail is aangenomen voor verzending.
	 */
	private function mail_eigenaar( $in, $tijdstip, $id, $order = null, $klant_mail_ok = true ) {
		$accent = $this->accent();

		$warning = '';
		if ( ! $klant_mail_ok ) {
			$warning = '<p style="margin:0 0 14px;padding:12px 14px;background:#fdecec;border:1px solid #f3b4b4;color:#7a1616;border-radius:7px;"><strong>' . esc_html( $this->t( 'mail_o_nomail' ) ) . '</strong></p>';
		}

		$extra = '';
		if ( $order ) {
			$extra = '<p style="margin:14px 0 0;"><strong>' . esc_html( $this->t( 'mail_o_wc' ) ) . '</strong> #' . esc_html( $order->get_id() ) . ' (' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . ')'
				. ' <a href="' . esc_url( $order->get_edit_order_url() ) . '" style="color:' . esc_attr( $accent ) . ';">' . esc_html( $this->t( 'mail_o_order' ) ) . '</a></p>';
		}

		// De lijst met herroepingen; daar staat de volledige verklaring per regel.
		$link = admin_url( 'edit.php?post_type=' . self::CPT );

		$body = $this->email_wrap(
			$this->t( 'mail_o_title' ),
			$warning
			. '<p style="margin:0 0 14px;">' . esc_html( $this->t( 'mail_o_intro' ) ) . '</p>'
			. $this->detail_table( $in, $tijdstip )
			. $extra
			. '<p style="margin:14px 0 0;"><a href="' . esc_url( $link ) . '" style="color:' . esc_attr( $accent ) . ';">' . esc_html( $this->t( 'mail_o_dashboard' ) ) . '</a></p>'
		);

		return (bool) wp_mail(
			$this->opt( 'eigenaar_email' ),
			$this->t( 'mail_o_subject', $in['bestelnr'] ? $in['bestelnr'] : $in['naam'] ),
			$body,
			$this->mail_headers()
		);
	}

	/**
	 * Zoekt de WooCommerce-bestelling bij de verklaring. Elk getal in het veld is
	 * een kandidaat ("#1234", "Bestelling 1234 van 12-06"); de bestelling telt
	 * alleen als het factuur-e-mailadres gelijk is aan het opgegeven adres.
	 */
	private function find_order( $in ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		// Vanuit Mijn account: de bestelling staat vast, het eigendom is bij het invullen gecontroleerd.
		if ( ! empty( $in['order_id'] ) ) {
			$order = wc_get_order( (int) $in['order_id'] );
			if ( $order instanceof WC_Order ) {
				return $order;
			}
		}
		if ( '' === $in['bestelnr'] || ! preg_match_all( '/\d+/', $in['bestelnr'], $m ) ) {
			return null;
		}
		foreach ( array_slice( array_unique( $m[0] ), 0, 5 ) as $num ) {
			$order = (int) $num > 0 ? wc_get_order( (int) $num ) : null;
			// Alleen echte bestellingen: een terugbetaling heeft geen factuuradres.
			if ( $order instanceof WC_Order && strtolower( $order->get_billing_email() ) === strtolower( $in['email'] ) ) {
				return $order;
			}
		}
		return null;
	}

	/* ---------------------------------------------------------------------
	 * WooCommerce: knop in Mijn account
	 * ------------------------------------------------------------------- */

	/** De bestelling, als de ingelogde bezoeker de klant van die bestelling is. Anders null. */
	private function owned_order( $order_id ) {
		if ( $order_id <= 0 || ! is_user_logged_in() || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return ( $order instanceof WC_Order && (int) $order->get_customer_id() === get_current_user_id() ) ? $order : null;
	}

	/**
	 * Toont de knop zolang de bestelling loopt, en daarna tot het ingestelde aantal
	 * dagen na afronden. De knop is een gemak voor de ingelogde klant; het formulier
	 * zelf blijft voor iedereen bereikbaar, ook daarna.
	 */
	private function order_can_withdraw( $order ) {
		$days = (int) $this->opt( 'account_dagen' );
		$can  = false;
		if ( $days > 0 && $order instanceof WC_Order && $order->has_status( array( 'processing', 'on-hold', 'completed' ) ) ) {
			$done = $order->get_date_completed();
			// Nog niet afgerond: de bedenktijd is nog niet begonnen.
			$can = ! $done || time() <= $done->getTimestamp() + $days * DAY_IN_SECONDS;
		}
		return (bool) apply_filters( 'd072_herr_order_can_withdraw', $can, $order );
	}

	public function account_order_action( $actions, $order ) {
		if ( $this->order_can_withdraw( $order ) ) {
			$actions['d072_herroepen'] = array(
				'url'  => add_query_arg( 'd072_order', $order->get_id(), $this->form_target_url() ),
				'name' => $this->t( 'account_btn' ),
			);
		}
		return $actions;
	}

	/** Vult het formulier voor als de ingelogde klant vanuit Mijn account komt. */
	private function prefill_from_order() {
		$order = $this->owned_order( isset( $_GET['d072_order'] ) ? absint( wp_unslash( $_GET['d072_order'] ) ) : 0 );
		if ( ! $order ) {
			return array();
		}
		$created = $order->get_date_created();
		return array(
			'naam'        => $this->clip( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ), 'naam' ),
			'email'       => $order->get_billing_email(),
			'bestelnr'    => '#' . $order->get_order_number(),
			'besteldatum' => $created ? $created->date_i18n( 'd-m-Y' ) : '',
			'reden'       => '',
			'order_id'    => $order->get_id(),
		);
	}

	/* ---------------------------------------------------------------------
	 * Privacytools van WordPress (Gereedschap > Persoonlijke gegevens)
	 * ------------------------------------------------------------------- */

	public function register_exporter( $exporters ) {
		$exporters['d072-herroeping'] = array(
			'exporter_friendly_name' => $this->t( 'cpt_name' ),
			'callback'               => array( $this, 'privacy_export' ),
		);
		return $exporters;
	}

	public function register_eraser( $erasers ) {
		$erasers['d072-herroeping'] = array(
			'eraser_friendly_name' => $this->t( 'cpt_name' ),
			'callback'             => array( $this, 'privacy_erase' ),
		);
		return $erasers;
	}

	/** Herroepingen op een e-mailadres, vijftig per keer. */
	private function privacy_posts( $email, $page ) {
		return get_posts(
			array(
				'post_type'      => self::CPT,
				'post_status'    => 'private',
				'posts_per_page' => 50,
				'paged'          => max( 1, (int) $page ),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_key'       => '_d072_email', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $email, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	public function privacy_export( $email, $page = 1 ) {
		$posts = $this->privacy_posts( $email, $page );
		$items = array();
		foreach ( $posts as $post ) {
			$items[] = array(
				'group_id'    => 'd072-herroepingen',
				'group_label' => $this->t( 'cpt_name' ),
				'item_id'     => 'herroeping-' . $post->ID,
				'data'        => array(
					array(
						'name'  => $this->t( 'th_tijdstip' ),
						'value' => get_post_meta( $post->ID, '_d072_tijdstip', true ),
					),
					array(
						'name'  => $this->t( 'col_statement' ),
						'value' => nl2br( esc_html( trim( $post->post_content ) ) ),
					),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => count( $posts ) < 50,
		);
	}

	/**
	 * Wist herroepingen alleen als de winkel dat in de instellingen heeft aangezet.
	 * Standaard blijven ze bewaard: het is de vastlegging van een wettelijke verklaring.
	 */
	public function privacy_erase( $email, $page = 1 ) {
		$erase = (bool) $this->opt( 'wis_op_verzoek' );
		// Bij wissen schuift de lijst op, dus steeds de eerste pagina.
		$posts  = $this->privacy_posts( $email, $erase ? 1 : $page );
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $posts ) < 50,
		);
		foreach ( $posts as $post ) {
			if ( $erase && wp_delete_post( $post->ID, true ) ) {
				$result['items_removed'] = true;
			} else {
				$result['items_retained'] = true;
				$result['messages'][]     = $this->t( 'privacy_retained', $post->post_title );
			}
		}
		return $result;
	}

	/** Tekstvoorstel voor het privacybeleid (Instellingen > Privacy > Beleidsgids). */
	public function privacy_policy_content() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( $this->t( 'cpt_name' ), '<p>' . esc_html( $this->t( 'privacy_policy' ) ) . '</p>' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Views (self-contained kleuren, dark-mode-proof)
	 * ------------------------------------------------------------------- */

	/**
	 * Gedeelde component-CSS (velden, knoppen, tabellen). Accent-afhankelijk.
	 * Gebruikt door zowel de standalone-pagina als de inline-shortcode, zodat
	 * de styling op één plek leeft.
	 */
	private function component_rules( $accent, $ink ) {
		return '
		.d072-card h1,.d072-embed h1{margin:0 0 6px;font-size:24px;color:#1a1a1a;}
		.d072-lede{margin:0 0 22px;color:#52525b;}
		.d072-field{margin:0 0 16px;}
		.d072-field label{display:block;font-weight:600;margin:0 0 6px;color:#1a1a1a;}
		.d072-field input,.d072-field textarea{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #c4c4cc;border-radius:7px;font-size:16px;background:#ffffff;color:#1a1a1a;}
		.d072-field .hint{font-size:13px;color:#71717a;margin:5px 0 0;}
		.d072-req{color:#c0392b;}
		.d072-hp{position:absolute;left:-9999px;}
		.d072-logo{margin:0 0 18px;}
		.d072-btn{display:inline-block;background:' . esc_attr( $accent ) . ';color:' . esc_attr( $ink ) . ';border:none;border-radius:7px;padding:13px 22px;font-size:16px;font-weight:600;cursor:pointer;text-decoration:none;}
		.d072-btn-ghost{display:inline-block;background:#ffffff;color:#1a1a1a;border:1px solid #c4c4cc;border-radius:7px;padding:13px 22px;font-size:16px;font-weight:600;cursor:pointer;text-decoration:none;margin-right:10px;}
		.d072-errors{background:#fdecec;border:1px solid #f3b4b4;color:#7a1616;border-radius:7px;padding:12px 14px;margin:0 0 20px;}
		.d072-errors ul{margin:6px 0 0;padding-left:18px;}
		.d072-summary{width:100%;border-collapse:collapse;margin:0 0 4px;}
		.d072-summary th,.d072-summary td{text-align:left;padding:9px 10px;border-bottom:1px solid #ececef;font-size:15px;vertical-align:top;color:#1a1a1a;}
		.d072-summary th{width:42%;color:#52525b;font-weight:600;}
		.d072-ok{background:#eaf7ee;border:1px solid #b6e0c2;color:#1c6b35;border-radius:7px;padding:14px 16px;margin:0 0 20px;}
		.d072-back{display:inline-block;margin-top:22px;color:#52525b;text-decoration:none;font-size:14px;}';
	}

	private function render_page( $inner ) {
		// Minimal, theme-onafhankelijk: eigen pagina-shell zodat de functie
		// altijd toonbaar is, ongeacht het actieve thema.
		status_header( 200 );
		nocache_headers();
		$shop   = esc_html( $this->opt( 'shopnaam' ) );
		$accent = $this->accent();
		$ink    = $this->ink_on( $accent );
		$logo   = $this->logo_html( 44 );
		$title  = esc_html( $this->t( 'page_title', $this->opt( 'shopnaam' ) ) );
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo $title; ?></title>
	<style>
		body{margin:0;background:#f4f4f5;color:#1a1a1a;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;line-height:1.6;}
		.d072-wrap{max-width:640px;margin:0 auto;padding:40px 20px;}
		.d072-card{background:#ffffff;color:#1a1a1a;border:1px solid #e4e4e7;border-radius:10px;padding:28px 28px 32px;}
		.d072-foot{margin-top:18px;font-size:13px;color:#a1a1aa;text-align:center;}
<?php echo $this->component_rules( $accent, $ink ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	</style>
</head>
<body>
	<div class="d072-wrap">
		<div class="d072-card">
			<?php if ( $logo ) : ?><div class="d072-logo"><?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput ?></div><?php endif; ?>
			<?php echo $inner; // phpcs:ignore WordPress.Security.EscapeOutput ?>
		</div>
		<p class="d072-foot"><?php echo $shop; ?></p>
	</div>
</body>
</html>
		<?php
	}

	private function field( $name, $label, $value, $type = 'text', $required = true, $hint = '' ) {
		$req = $required ? ' <span class="d072-req">*</span>' : '';
		$max = isset( self::MAXLEN[ $name ] ) ? ' maxlength="' . (int) self::MAXLEN[ $name ] . '"' : '';
		$out = '<div class="d072-field"><label for="d072_' . esc_attr( $name ) . '">' . esc_html( $label ) . $req . '</label>';
		if ( 'textarea' === $type ) {
			$out .= '<textarea id="d072_' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="3"' . $max . '>' . esc_textarea( $value ) . '</textarea>';
		} else {
			$out .= '<input id="d072_' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $max . ( $required ? ' required' : '' ) . '>';
		}
		if ( $hint ) {
			$out .= '<p class="hint">' . esc_html( $hint ) . '</p>';
		}
		$out .= '</div>';
		return $out;
	}

	private function view_form( $errors = array(), $in = array(), $action = '' ) {
		$action = $action ? $action : $this->form_url();
		$in     = wp_parse_args(
			$in,
			array( 'naam' => '', 'email' => '', 'bestelnr' => '', 'besteldatum' => '', 'reden' => '', 'order_id' => 0 )
		);

		$html  = '<h1>' . esc_html( $this->t( 'form_h1' ) ) . '</h1>';
		$html .= '<p class="d072-lede">' . esc_html( $this->opt( 'intro_tekst' ) ) . '</p>';

		if ( $errors ) {
			$html .= '<div class="d072-errors"><strong>' . esc_html( $this->t( 'errors_header' ) ) . '</strong><ul>';
			foreach ( $errors as $e ) {
				$html .= '<li>' . esc_html( $e ) . '</li>';
			}
			$html .= '</ul></div>';
		}

		$html .= '<form method="post" action="' . esc_url( $action ) . '">';
		$html .= wp_nonce_field( self::NONCE, self::NONCE, true, false );
		$html .= '<input type="hidden" name="d072_step" value="bevestig">';
		if ( ! empty( $in['order_id'] ) ) {
			$html .= '<input type="hidden" name="d072_order" value="' . (int) $in['order_id'] . '">';
		}
		$html .= '<label class="d072-hp" aria-hidden="true">' . esc_html( $this->t( 'honeypot' ) ) . '<input type="text" name="website" tabindex="-1" autocomplete="off"></label>';
		$html .= $this->field( 'naam', $this->t( 'label_naam' ), $in['naam'] );
		$html .= $this->field( 'email', $this->t( 'label_email' ), $in['email'], 'email', true, $this->t( 'hint_email' ) );
		$html .= $this->field( 'bestelnr', $this->t( 'label_bestelnr' ), $in['bestelnr'] );
		$html .= $this->field( 'besteldatum', $this->t( 'label_besteldatum' ), $in['besteldatum'], 'text', false, $this->t( 'hint_besteldatum' ) );
		$html .= $this->field( 'reden', $this->t( 'label_reden' ), $in['reden'], 'textarea', false, $this->t( 'hint_reden' ) );
		$html .= '<button type="submit" class="d072-btn">' . esc_html( $this->t( 'btn_next' ) ) . '</button>';
		$html .= '</form>';

		return $html;
	}

	private function detail_table( $in, $tijdstip ) {
		$rows  = '<table class="d072-summary">';
		$rows .= '<tr><th>' . esc_html( $this->t( 'th_naam' ) ) . '</th><td>' . esc_html( $in['naam'] ) . '</td></tr>';
		$rows .= '<tr><th>' . esc_html( $this->t( 'th_email' ) ) . '</th><td>' . esc_html( $in['email'] ) . '</td></tr>';
		$rows .= '<tr><th>' . esc_html( $this->t( 'th_bestelling' ) ) . '</th><td>' . esc_html( $in['bestelnr'] ) . '</td></tr>';
		if ( '' !== $in['besteldatum'] ) {
			$rows .= '<tr><th>' . esc_html( $this->t( 'th_besteldatum' ) ) . '</th><td>' . esc_html( $in['besteldatum'] ) . '</td></tr>';
		}
		if ( '' !== $in['reden'] ) {
			$rows .= '<tr><th>' . esc_html( $this->t( 'th_reden' ) ) . '</th><td>' . nl2br( esc_html( $in['reden'] ) ) . '</td></tr>';
		}
		$rows .= '<tr><th>' . esc_html( $this->t( 'th_tijdstip' ) ) . '</th><td>' . esc_html( mysql2date( $this->t( 'date_short' ), $tijdstip ) ) . '</td></tr>';
		$rows .= '</table>';
		return $rows;
	}

	private function view_confirm( $in, $action = '' ) {
		$action = $action ? $action : $this->form_url();
		$now    = current_time( 'mysql' );

		$html  = '<h1>' . esc_html( $this->t( 'confirm_h1' ) ) . '</h1>';
		$html .= '<p class="d072-lede">' . esc_html( $this->t( 'confirm_lede' ) ) . '</p>';
		$html .= $this->detail_table( $in, $now );

		$html .= '<form method="post" action="' . esc_url( $action ) . '" style="margin-top:22px;">';
		$html .= wp_nonce_field( self::NONCE, self::NONCE, true, false );
		$html .= '<input type="hidden" name="d072_step" value="verwerk">';
		// Het token wijst naar de invoer die hierboven staat; die wordt vastgelegd.
		// De verborgen velden dienen alleen om het formulier opnieuw te vullen als het token is verlopen.
		$html .= '<input type="hidden" name="d072_token" value="' . esc_attr( $this->issue_token( $in ) ) . '">';
		foreach ( array( 'naam', 'email', 'bestelnr', 'besteldatum', 'reden' ) as $k ) {
			$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $in[ $k ] ) . '">';
		}
		if ( ! empty( $in['order_id'] ) ) {
			$html .= '<input type="hidden" name="d072_order" value="' . (int) $in['order_id'] . '">';
		}
		$html .= '<input type="hidden" name="website" value="">';
		$html .= '<a href="' . esc_url( $action ) . '" class="d072-btn-ghost">' . esc_html( $this->t( 'btn_back' ) ) . '</a>';
		$html .= '<button type="submit" class="d072-btn">' . esc_html( $this->t( 'btn_confirm' ) ) . '</button>';
		$html .= '</form>';

		return $html;
	}

	private function view_done( $in, $tijdstip, $mail_ok = true ) {
		$datum = mysql2date( $this->t( 'date_long' ), $tijdstip );

		$html = '<h1>' . esc_html( $this->t( 'done_h1' ) ) . '</h1>';
		if ( $mail_ok ) {
			$html .= '<div class="d072-ok">' . esc_html( $this->t( 'done_msg', $datum, $in['email'] ) ) . '</div>';
		} else {
			// Geen bevestiging per mail: dan is deze pagina het bewijs dat de klant in handen heeft.
			$html .= '<div class="d072-errors">' . esc_html( $this->t( 'done_msg_nomail', $datum, $in['email'], $this->opt( 'shopnaam' ) ) ) . '</div>';
		}
		$html .= $this->detail_table( $in, $tijdstip );
		$html .= '<a class="d072-back" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html( $this->t( 'back_to_site' ) ) . '</a>';
		return $html;
	}

	/** Bevestigingspagina waarvan het token niet (meer) bekend is. Toont geen gegevens. */
	private function view_expired( $action = '' ) {
		$action = $action ? $action : $this->form_url();

		$html  = '<h1>' . esc_html( $this->t( 'form_h1' ) ) . '</h1>';
		$html .= '<p class="d072-lede">' . esc_html( $this->t( 'done_expired' ) ) . '</p>';
		$html .= '<a class="d072-btn-ghost" href="' . esc_url( $action ) . '">' . esc_html( $this->t( 'form_h1' ) ) . '</a>';
		return $html;
	}

	/* ---------------------------------------------------------------------
	 * E-mail wrapper (self-contained, dark-mode-proof)
	 * ------------------------------------------------------------------- */

	private function email_wrap( $titel, $inner ) {
		$accent = $this->accent();
		$ink    = $this->ink_on( $accent );
		$logo   = $this->opt( 'logo_url' );
		$header = $logo
			? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $this->opt( 'shopnaam' ) ) . '" style="max-height:34px;width:auto;">'
			: esc_html( $titel );

		return '<div style="background:#f4f4f5;padding:24px 0;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
			. '<div style="max-width:560px;margin:0 auto;background:#ffffff;color:#1a1a1a;border:1px solid #e4e4e7;border-radius:10px;overflow:hidden;">'
			. '<div style="background:' . esc_attr( $accent ) . ';color:' . esc_attr( $ink ) . ';padding:18px 24px;font-size:18px;font-weight:600;">' . $header . '</div>'
			. '<div style="padding:24px;color:#1a1a1a;line-height:1.6;font-size:15px;">' . $inner . '</div>'
			. '</div></div>';
	}

	/* ---------------------------------------------------------------------
	 * Knop: footer-injectie + shortcode
	 * ------------------------------------------------------------------- */

	public function footer_button() {
		$pid = (int) $this->opt( 'pagina_id' );
		// Niet tonen als injectie uit staat, op de route zelf, of op de herroep-pagina.
		if ( ! $this->opt( 'footer_injectie' ) || $this->is_request() || ( $pid && is_page( $pid ) ) ) {
			return;
		}
		$label = esc_html( $this->opt( 'footer_label' ) );
		$url   = esc_url( $this->form_target_url() );
		echo '<div class="d072-herr-footer" style="text-align:center;padding:14px 16px;font-size:13px;">'
			. '<a href="' . $url . '" style="color:inherit;text-decoration:underline;opacity:.85;">' . $label . '</a>'
			. '</div>';
	}

	public function shortcode_button( $atts ) {
		$atts  = shortcode_atts(
			array(
				'label' => $this->opt( 'footer_label' ),
				'stijl' => 'knop', // 'knop' of 'link'
			),
			$atts,
			'herroepingsknop'
		);
		$url = esc_url( $this->form_target_url() );
		if ( 'link' === $atts['stijl'] ) {
			return '<a href="' . $url . '">' . esc_html( $atts['label'] ) . '</a>';
		}
		$accent = $this->accent();
		$ink    = $this->ink_on( $accent );
		return '<a href="' . $url . '" style="display:inline-block;background:' . esc_attr( $accent ) . ';color:' . esc_attr( $ink ) . ';text-decoration:none;border-radius:7px;padding:11px 18px;font-weight:600;">' . esc_html( $atts['label'] ) . '</a>';
	}

	/**
	 * Rendert het volledige formulier (incl. twee-staps-flow) inline op een
	 * normale WordPress-pagina. Gebruik: maak een pagina aan, plaats hier
	 * [herroepingsformulier], en link er in het menu naartoe.
	 */
	public function shortcode_formulier( $atts ) {
		$action = get_permalink();
		if ( ! $action ) {
			$action = home_url( add_query_arg( array() ) );
		}
		$accent = $this->accent();
		$ink    = $this->ink_on( $accent );
		$logo   = $this->logo_html( 44 );

		$css = '<style>' . $this->component_rules( $accent, $ink ) . ' .d072-embed{max-width:640px;margin:0 auto;}</style>';

		return $css . '<div class="d072-embed">'
			. ( $logo ? '<div class="d072-logo">' . $logo . '</div>' : '' )
			. $this->flow_html( $action )
			. '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Eerste installatie
	 *
	 * Een nieuwe installatie krijgt een conceptpagina met het formulier erop en
	 * een melding in het beheer tot die pagina is gepubliceerd en er een link
	 * naartoe staat. De automatische footer-link staat dan uit.
	 *
	 * Een installatie van vóór 1.5.0 blijft zoals ze was: de footer-link die daar
	 * op de oude standaard (aan) leunde, wordt vastgelegd als aan, en er komt
	 * geen pagina en geen melding. Hetzelfde geldt voor de mu-vorm, die door de
	 * beheerder van de site wordt ingericht.
	 * ------------------------------------------------------------------- */

	private function is_mu() {
		return defined( 'WPMU_PLUGIN_DIR' ) && 0 === strpos( wp_normalize_path( D072_HERR_DIR ), wp_normalize_path( WPMU_PLUGIN_DIR ) );
	}

	private function setup_state() {
		$state = get_option( self::SETUP );
		return is_array( $state ) ? $state : array();
	}

	public function maybe_setup() {
		$state = get_option( self::SETUP );

		if ( false === $state ) {
			$saved    = get_option( self::OPTION );
			$had_data = is_array( $saved ) || false !== get_option( 'd072_herr_flushed' ) || get_posts(
				array(
					'post_type'      => self::CPT,
					'post_status'    => 'private',
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			);

			if ( $had_data ) {
				// De oude standaard was: footer-link aan. Leg die vast waar hij niet expliciet is opgeslagen.
				$saved = is_array( $saved ) ? $saved : array();
				if ( ! isset( $saved['footer_injectie'] ) ) {
					$saved['footer_injectie'] = 1;
					update_option( self::OPTION, $saved );
				}
			}

			$state = array(
				'soort' => $had_data ? 'bestaand' : ( $this->is_mu() ? 'beheerd' : 'nieuw' ),
				'link'  => ( $had_data || $this->is_mu() ) ? 'zelf' : '',
			);
			// add_option: bij twee gelijktijdige verzoeken wint er één.
			if ( ! add_option( self::SETUP, $state ) ) {
				return;
			}
		}

		// De pagina maken we pas aan als een beheerder in het beheer komt, zodat hij een auteur heeft.
		if ( is_array( $state ) && isset( $state['soort'] ) && 'nieuw' === $state['soort'] && empty( $state['pagina'] )
			&& is_admin() && ! wp_doing_ajax() && current_user_can( 'manage_options' ) ) {
			$state['pagina'] = 'klaar';
			update_option( self::SETUP, $state ); // eerst markeren: nooit twee pagina's.

			if ( (int) $this->opt( 'pagina_id' ) <= 0 ) {
				$pid = wp_insert_post(
					array(
						'post_type'      => 'page',
						'post_status'    => 'draft',
						'post_title'     => $this->t( 'page_default_title' ),
						'post_name'      => $this->t( 'page_default_slug' ),
						'post_content'   => '<!-- wp:d072/herroepingsformulier /-->',
						'comment_status' => 'closed',
						'ping_status'    => 'closed',
					)
				);
				if ( $pid && ! is_wp_error( $pid ) ) {
					$this->save_option( 'pagina_id', (int) $pid );
				}
			}
		}
	}

	/** Slaat één instelling op en laat de rest zoals die is opgeslagen. */
	private function save_option( $key, $value ) {
		$saved         = get_option( self::OPTION );
		$saved         = is_array( $saved ) ? $saved : array();
		$saved[ $key ] = $value;
		// De sanitize-callback vult ontbrekende sleutels; geef daarom wat nu geldt mee.
		update_option( self::OPTION, wp_parse_args( $saved, $this->options() ) );
	}

	/** Staat er, voor zover de plugin dat kan zien, een link naar het formulier? */
	private function link_placed() {
		$state = $this->setup_state();
		if ( ( isset( $state['link'] ) && 'zelf' === $state['link'] ) || $this->opt( 'footer_injectie' ) ) {
			return true;
		}
		$pid = (int) $this->opt( 'pagina_id' );
		if ( $pid <= 0 ) {
			return false;
		}
		foreach ( wp_get_nav_menus() as $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
				if ( 'page' === $item->object && (int) $item->object_id === $pid ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Welke stappen staan nog open? Alleen bij een nieuwe installatie. */
	private function setup_steps() {
		$state = $this->setup_state();
		if ( ! isset( $state['soort'] ) || 'nieuw' !== $state['soort'] ) {
			return array( 'pagina' => false, 'link' => false );
		}
		$pid    = (int) $this->opt( 'pagina_id' );
		$status = $pid > 0 ? get_post_status( $pid ) : false;
		return array(
			'pagina' => $status && ! in_array( $status, array( 'publish', 'trash' ), true ),
			'link'   => ! $this->link_placed(),
		);
	}

	private function setup_url( $stap ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=d072_herr_setup&stap=' . $stap ), 'd072_herr_setup' );
	}

	public function setup_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'settings_page_d072-herroeping' ), true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$steps = $this->setup_steps();
		if ( ! $steps['pagina'] && ! $steps['link'] ) {
			return;
		}
		$pid = (int) $this->opt( 'pagina_id' );
		?>
		<div class="notice notice-warning">
			<p><strong>Herroepingsfunctie: nog niet zichtbaar voor je klanten</strong></p>
			<?php if ( $steps['pagina'] ) : ?>
				<p>Stap 1 van 2. De pagina <strong><?php echo esc_html( get_the_title( $pid ) ); ?></strong> staat klaar als concept, met het herroepingsformulier erop.</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $this->setup_url( 'publiceer' ) ); ?>">Pagina publiceren</a>
					<a class="button" href="<?php echo esc_url( (string) get_edit_post_link( $pid ) ); ?>">Eerst bekijken</a>
				</p>
			<?php else : ?>
				<p>Stap 2 van 2. Zet een link naar het herroepingsformulier op een plek die op elke pagina zichtbaar is, bijvoorbeeld het menu in je footer. De knop moet de hele bedenktijd makkelijk te vinden zijn.</p>
				<?php $menus = $pid > 0 ? wp_get_nav_menus() : array(); ?>
				<?php if ( $menus ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 8px;">
						<input type="hidden" name="action" value="d072_herr_setup">
						<input type="hidden" name="stap" value="menu">
						<?php wp_nonce_field( 'd072_herr_setup' ); ?>
						<label for="d072_menu" class="screen-reader-text">Menu</label>
						<select name="menu" id="d072_menu">
							<?php foreach ( $menus as $menu ) : ?>
								<option value="<?php echo esc_attr( $menu->term_id ); ?>"><?php echo esc_html( $menu->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button button-primary">Zet de link in dit menu</button>
					</form>
				<?php else : ?>
					<p>Werk je met de site-editor, voeg dan het blok <em>Herroepingsknop</em> toe aan je footer.</p>
				<?php endif; ?>
				<p>
					<a class="button" href="<?php echo esc_url( $this->setup_url( 'zelf' ) ); ?>">Ik heb de link zelf geplaatst</a>
					<a class="button" href="<?php echo esc_url( $this->setup_url( 'footer' ) ); ?>">Zet een eenvoudige link onder de footer</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Verwerkt de knoppen uit de melding. */
	public function setup_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'Je hebt geen rechten voor deze actie.' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'd072_herr_setup' );

		$stap = isset( $_REQUEST['stap'] ) ? sanitize_key( wp_unslash( $_REQUEST['stap'] ) ) : '';
		$pid  = (int) $this->opt( 'pagina_id' );

		if ( 'publiceer' === $stap && $pid > 0 && current_user_can( 'publish_post', $pid ) ) {
			wp_publish_post( $pid );
		} elseif ( 'menu' === $stap && $pid > 0 ) {
			$menu = isset( $_POST['menu'] ) ? absint( wp_unslash( $_POST['menu'] ) ) : 0;
			if ( $menu && is_nav_menu( $menu ) && current_user_can( 'edit_theme_options' ) ) {
				wp_update_nav_menu_item(
					$menu,
					0,
					array(
						'menu-item-object-id' => $pid,
						'menu-item-object'    => 'page',
						'menu-item-type'      => 'post_type',
						'menu-item-status'    => 'publish',
					)
				);
			}
		} elseif ( 'footer' === $stap ) {
			$this->save_option( 'footer_injectie', 1 );
		} elseif ( 'zelf' === $stap ) {
			$state         = $this->setup_state();
			$state['link'] = 'zelf';
			update_option( self::SETUP, $state );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'options-general.php?page=d072-herroeping' ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Blokken voor de blokeditor
	 *
	 * Twee blokken, met dezelfde uitvoer als de shortcodes: het formulier en de
	 * knop. De uitvoer komt van de server, dus een wijziging in de instellingen
	 * (accentkleur, tekst, pagina) werkt door zonder de pagina opnieuw op te slaan.
	 * ------------------------------------------------------------------- */

	public function register_blocks() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		// D072_HERR_DIR is de map waar assets/ in staat, zowel bij de gewone plugin als bij de mu-vorm.
		wp_register_script(
			'd072-herr-blocks',
			plugins_url( 'assets/blocks.js', D072_HERR_DIR . '/herroeping.php' ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components' ),
			D072_HERR_VERSION,
			true
		);

		$accent = $this->accent();
		wp_add_inline_script(
			'd072-herr-blocks',
			'window.d072HerrBlocks = ' . wp_json_encode(
				array(
					'formTitle'         => $this->t( 'block_form_title' ),
					'formDescription'   => $this->t( 'block_form_desc' ),
					'formHint'          => $this->t( 'block_form_hint' ),
					'buttonTitle'       => $this->t( 'block_btn_title' ),
					'buttonDescription' => $this->t( 'block_btn_desc' ),
					'labelLabel'        => $this->t( 'block_label' ),
					'labelHelp'         => $this->t( 'block_label_help' ),
					'styleLabel'        => $this->t( 'block_style' ),
					'styleButton'       => $this->t( 'block_style_button' ),
					'styleLink'         => $this->t( 'block_style_link' ),
					'defaultLabel'      => $this->opt( 'footer_label' ),
					'accent'            => $accent,
					'ink'               => $this->ink_on( $accent ),
				)
			) . ';',
			'before'
		);

		register_block_type(
			'd072/herroepingsformulier',
			array(
				'api_version'     => 3,
				'editor_script'   => 'd072-herr-blocks',
				'render_callback' => array( $this, 'block_formulier' ),
			)
		);
		register_block_type(
			'd072/herroepingsknop',
			array(
				'api_version'     => 3,
				'editor_script'   => 'd072-herr-blocks',
				'attributes'      => array(
					'label' => array(
						'type'    => 'string',
						'default' => '',
					),
					'stijl' => array(
						'type'    => 'string',
						'default' => 'knop',
					),
				),
				'render_callback' => array( $this, 'block_knop' ),
			)
		);
	}

	public function block_formulier() {
		return $this->shortcode_formulier( array() );
	}

	public function block_knop( $attributes ) {
		$atts = array( 'stijl' => ( isset( $attributes['stijl'] ) && 'link' === $attributes['stijl'] ) ? 'link' : 'knop' );
		if ( isset( $attributes['label'] ) && '' !== trim( $attributes['label'] ) ) {
			$atts['label'] = sanitize_text_field( $attributes['label'] );
		}
		return '<div class="wp-block-d072-herroepingsknop">' . $this->shortcode_button( $atts ) . '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Instellingenpagina (admin-facing, Nederlands)
	 * ------------------------------------------------------------------- */

	public function settings_page() {
		add_options_page(
			'Herroepingsfunctie',
			'Herroepingsfunctie',
			'manage_options',
			'd072-herroeping',
			array( $this, 'render_settings' )
		);
	}

	public function register_settings() {
		register_setting(
			'd072_herr_group',
			self::OPTION,
			array( 'sanitize_callback' => array( $this, 'sanitize_settings' ) )
		);
	}

	public function sanitize_settings( $input ) {
		$d = $this->defaults();
		return array(
			'taal'            => isset( $input['taal'] ) && array_key_exists( $input['taal'], $this->languages() ) ? $input['taal'] : $d['taal'],
			'shopnaam'        => isset( $input['shopnaam'] ) ? sanitize_text_field( $input['shopnaam'] ) : $d['shopnaam'],
			'eigenaar_email'  => isset( $input['eigenaar_email'] ) && is_email( $input['eigenaar_email'] ) ? sanitize_email( $input['eigenaar_email'] ) : $d['eigenaar_email'],
			'afzender_naam'   => isset( $input['afzender_naam'] ) ? sanitize_text_field( $input['afzender_naam'] ) : $d['afzender_naam'],
			'afzender_email'  => isset( $input['afzender_email'] ) && is_email( $input['afzender_email'] ) ? sanitize_email( $input['afzender_email'] ) : $d['afzender_email'],
			'accent'          => isset( $input['accent'] ) && sanitize_hex_color( $input['accent'] ) ? sanitize_hex_color( $input['accent'] ) : $d['accent'],
			'logo_url'        => isset( $input['logo_url'] ) ? esc_url_raw( trim( $input['logo_url'] ) ) : $d['logo_url'],
			'pagina_id'       => isset( $input['pagina_id'] ) ? (int) $input['pagina_id'] : 0,
			'footer_injectie' => empty( $input['footer_injectie'] ) ? 0 : 1,
			'account_dagen'   => isset( $input['account_dagen'] ) ? max( 0, min( 365, (int) $input['account_dagen'] ) ) : $d['account_dagen'],
			'wis_op_verzoek'  => empty( $input['wis_op_verzoek'] ) ? 0 : 1,
			'footer_label'    => isset( $input['footer_label'] ) ? sanitize_text_field( $input['footer_label'] ) : $d['footer_label'],
			'intro_tekst'     => isset( $input['intro_tekst'] ) ? sanitize_textarea_field( $input['intro_tekst'] ) : $d['intro_tekst'],
		);
	}

	public function render_settings() {
		$o = $this->options();
		?>
		<div class="wrap">
			<h1>Herroepingsfunctie</h1>
			<p>Wettelijk verplichte digitale herroepingsfunctie (per 19-06-2026).</p>
			<p><strong>Aanbevolen werkwijze:</strong> maak een pagina aan (bijv. "Herroepen"), zet daar het blok <em>Herroepingsformulier</em> of de shortcode <code>[herroepingsformulier]</code> op, kies die pagina hieronder, en link er in het menu naartoe. Als je geen pagina kiest, werkt het formulier automatisch op de losse route
				<a href="<?php echo esc_url( $this->form_url() ); ?>" target="_blank"><?php echo esc_html( $this->form_url() ); ?></a> als vangnet.
				De knop kun je los plaatsen met het blok <em>Herroepingsknop</em> of met <code>[herroepingsknop]</code>.</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'd072_herr_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="taal">Taal van het formulier</label></th>
						<td><select name="<?php echo esc_attr( self::OPTION ); ?>[taal]" id="taal">
							<?php foreach ( $this->languages() as $code => $naam ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $o['taal'], $code ); ?>><?php echo esc_html( $naam ); ?></option>
							<?php endforeach; ?>
							</select>
						<p class="description">Taal van het klant-formulier, de bevestigings- en meldingsmail. Zet dit op de taal van de webshop. Standaard afgeleid van de site-taal. De introtekst en knoptekst hieronder pas je zelf aan bij een taalwissel.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="shopnaam">Shopnaam</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[shopnaam]" id="shopnaam" type="text" class="regular-text" value="<?php echo esc_attr( $o['shopnaam'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="eigenaar_email">Meldingen naar (eigenaar)</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[eigenaar_email]" id="eigenaar_email" type="email" class="regular-text" value="<?php echo esc_attr( $o['eigenaar_email'] ); ?>">
						<p class="description">Hier komt de melding van een nieuwe herroeping binnen.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="afzender_naam">Afzender-naam</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[afzender_naam]" id="afzender_naam" type="text" class="regular-text" value="<?php echo esc_attr( $o['afzender_naam'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="afzender_email">Afzender-e-mailadres</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[afzender_email]" id="afzender_email" type="email" class="regular-text" value="<?php echo esc_attr( $o['afzender_email'] ); ?>">
						<p class="description">Gebruik een adres op het eigen sitedomein (i.v.m. DMARC), niet een ander mail-domein met p=reject.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="accent">Accentkleur (huisstijl)</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[accent]" id="accent" type="color" value="<?php echo esc_attr( $this->accent() ); ?>" style="width:60px;height:36px;vertical-align:middle;padding:2px;">
						<code style="margin-left:8px;"><?php echo esc_html( $this->accent() ); ?></code>
						<p class="description">Kleur van de knoppen en de mailheader. Zet deze op de merkkleur van de klant. De tekstkleur op de knop wordt automatisch zwart of wit voor leesbaarheid.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="logo_url">Logo (optioneel)</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[logo_url]" id="logo_url" type="url" class="regular-text" value="<?php echo esc_attr( $o['logo_url'] ); ?>" placeholder="https://...">
						<p class="description">URL naar het logo van de klant. Verschijnt bovenaan het formulier en in de bevestigingsmail. Leeg laten = geen logo.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="pagina_id">Herroep-pagina</label></th>
						<td><?php
							wp_dropdown_pages(
								array(
									'name'              => esc_attr( self::OPTION ) . '[pagina_id]',
									'id'                => 'pagina_id',
									'selected'          => (int) $o['pagina_id'],
									'show_option_none'  => '— Geen (gebruik de losse route) —',
									'option_none_value' => 0,
								)
							);
							?>
						<p class="description">De pagina met <code>[herroepingsformulier]</code>. Knop en footer-link wijzen hier dan automatisch naartoe. Deze pagina wordt op <code>noindex</code> gezet.</p></td>
					</tr>
					<tr>
						<th scope="row">Footer-knop</th>
						<td><label><input name="<?php echo esc_attr( self::OPTION ); ?>[footer_injectie]" type="checkbox" value="1" <?php checked( $o['footer_injectie'], 1 ); ?>> Toon een eenvoudige herroep-link onder de footer.</label>
						<p class="description">Vangnet voor als je de link niet zelf in een menu of in de footer van je thema zet. Staat bij een nieuwe installatie uit.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="account_dagen">Knop in Mijn account</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[account_dagen]" id="account_dagen" type="number" min="0" max="365" class="small-text" value="<?php echo esc_attr( (int) $o['account_dagen'] ); ?>"> dagen
						<p class="description">Alleen met WooCommerce. Toont bij elke lopende bestelling in Mijn account de knop Herroepen, en bij een afgeronde bestelling tot dit aantal dagen na het afronden. De klant komt op het formulier met zijn gegevens al ingevuld. 0 zet de knop uit.</p></td>
					</tr>
					<tr>
						<th scope="row">Verwijderverzoeken</th>
						<td><label><input name="<?php echo esc_attr( self::OPTION ); ?>[wis_op_verzoek]" type="checkbox" value="1" <?php checked( $o['wis_op_verzoek'], 1 ); ?>> Wis de herroepingen van een klant bij een verwijderverzoek (Gereedschap, Persoonlijke gegevens wissen).</label>
						<p class="description">Staat dit uit, dan blijven herroepingen bij zo'n verzoek bewaard als vastlegging van de verklaring. Exporteren van de gegevens van een klant werkt altijd.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="footer_label">Knop-/link-tekst</label></th>
						<td><input name="<?php echo esc_attr( self::OPTION ); ?>[footer_label]" id="footer_label" type="text" class="regular-text" value="<?php echo esc_attr( $o['footer_label'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="intro_tekst">Introtekst op het formulier</label></th>
						<td><textarea name="<?php echo esc_attr( self::OPTION ); ?>[intro_tekst]" id="intro_tekst" rows="3" class="large-text"><?php echo esc_textarea( $o['intro_tekst'] ); ?></textarea></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
