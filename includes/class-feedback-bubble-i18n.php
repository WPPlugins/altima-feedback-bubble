<?php
/**
 * Language of the plugin.
 *
 * Every text goes through the WordPress translation functions with the text domain
 * altima-feedback-bubble. Translations ship in /languages as .l10n.php files (sources: tools/po/*.po);
 * translate.wordpress.org language packs take priority when installed.
 *
 * Setting "language" (Feedback → Settings → General):
 * - ''      follow WordPress: the site language on the site, the user's language in wp-admin
 *           (a translation from translate.wordpress.org wins when one is installed).
 * - 'hu_HU' always Hungarian (bubble, admin screens and emails), whatever the site language is.
 * - 'en_US' always English.
 *
 * @package AltimaFeedbackBubble
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translations.
 */
class Feedback_Bubble_I18n {

	const DOMAIN = 'altima-feedback-bubble';

	/**
	 * Messages per locale (false = no bundled file).
	 *
	 * @var array<string,array|false>
	 */
	private static $maps = array();

	/**
	 * Languages the plugin ships, as locale => native name.
	 *
	 * @return array
	 */
	public static function languages() {
		return array(
			'en_US' => 'English',
			'es_ES' => 'Español',
			'de_DE' => 'Deutsch',
			'fr_FR' => 'Français',
			'pt_BR' => 'Português (Brasil)',
			'it_IT' => 'Italiano',
			'ja'    => '日本語',
			'hu_HU' => 'Magyar',
		);
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'gettext_' . self::DOMAIN, array( __CLASS__, 'gettext' ), 99, 3 );
		add_filter( 'ngettext_' . self::DOMAIN, array( __CLASS__, 'ngettext' ), 99, 5 );
	}

	/**
	 * The fixed language from the settings, or '' to follow WordPress.
	 * Read straight from the option: the settings class itself translates its defaults.
	 *
	 * @return string
	 */
	public static function choice() {
		$saved  = get_option( 'feedback_bubble_settings', array() );
		$choice = is_array( $saved ) && isset( $saved['language'] ) ? (string) $saved['language'] : '';
		return isset( self::languages()[ $choice ] ) ? $choice : '';
	}

	/**
	 * Locale the plugin speaks right now.
	 *
	 * @return string
	 */
	public static function locale() {
		$choice = self::choice();
		return '' !== $choice ? $choice : determine_locale();
	}

	/**
	 * Bundled messages for a locale.
	 *
	 * @param string $locale Locale.
	 * @return array|false
	 */
	private static function map( $locale ) {
		if ( ! isset( self::$maps[ $locale ] ) ) {
			self::$maps[ $locale ] = false;
			if ( preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/', $locale ) ) {
				$file = self::file_for( $locale );
				if ( $file ) {
					$data = include $file;
					if ( is_array( $data ) && isset( $data['messages'] ) && is_array( $data['messages'] ) ) {
						self::$maps[ $locale ] = $data['messages'];
					}
				}
			}
		}
		return self::$maps[ $locale ];
	}

	/**
	 * Bundled file for a locale, falling back to the same language from another region
	 * (es_MX → es_ES, de_AT or de_DE_formal → de_DE, pt_PT → pt_BR, fr_CA → fr_FR).
	 *
	 * @param string $locale Locale.
	 * @return string Empty when no bundled file matches.
	 */
	private static function file_for( $locale ) {
		$dir   = FEEDBACK_BUBBLE_DIR . 'languages/' . self::DOMAIN . '-';
		$exact = $dir . $locale . '.l10n.php';
		if ( is_readable( $exact ) ) {
			return $exact;
		}
		$lang = strtok( $locale, '_' );
		foreach ( array_keys( self::languages() ) as $bundled ) {
			if ( strtok( $bundled, '_' ) === $lang && is_readable( $dir . $bundled . '.l10n.php' ) ) {
				return $dir . $bundled . '.l10n.php';
			}
		}
		return '';
	}

	/**
	 * Single text.
	 *
	 * @param string $translation Translation WordPress found.
	 * @param string $text        Original text.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function gettext( $translation, $text = '', $domain = '' ) {
		$choice = self::choice();
		if ( 'en_US' === $choice ) {
			return $text;
		}
		// Following WordPress: keep a translation it already found (e.g. a translate.wordpress.org language pack).
		if ( '' === $choice && $translation !== $text ) {
			return $translation;
		}
		$map = self::map( '' !== $choice ? $choice : determine_locale() );
		return $map && isset( $map[ $text ] ) && '' !== $map[ $text ] ? $map[ $text ] : $translation;
	}

	/**
	 * Singular/plural text.
	 *
	 * @param string $translation Translation WordPress found.
	 * @param string $single      Singular.
	 * @param string $plural      Plural.
	 * @param int    $number      Count.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public static function ngettext( $translation, $single = '', $plural = '', $number = 1, $domain = '' ) {
		$choice  = self::choice();
		$english = 1 === (int) $number ? $single : $plural;
		if ( 'en_US' === $choice ) {
			return $english;
		}
		if ( '' === $choice && $translation !== $english ) {
			return $translation;
		}
		$map = self::map( '' !== $choice ? $choice : determine_locale() );
		$key = $single . "\0" . $plural;
		if ( ! $map || ! isset( $map[ $key ] ) ) {
			return $translation;
		}
		$forms = explode( "\0", $map[ $key ] );
		return 1 === (int) $number ? $forms[0] : ( isset( $forms[1] ) ? $forms[1] : $forms[0] );
	}
}
