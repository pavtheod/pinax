<?php
/**
 * Αποθήκευση πινάκων στις ρυθμίσεις (options) του WordPress.
 *
 *   pinax_index         => array( id => όνομα )
 *   pinax_table_{id}    => array( name, settings, data, source, updated )
 *   pinax_draft_{id}    => προεπισκόπηση που δεν έχει δημοσιευτεί
 *   pinax_global        => γενικές ρυθμίσεις (χρώμα επικεφαλίδας, σκίαση γραμμών)
 *
 * @package Pinax
 */

defined( 'ABSPATH' ) || exit;

class Pinax_Store {

	const DEFAULT_HEAD   = '#285d87';
	const DEFAULT_STRIPE = '#f7f9fb';

	public static function index() {
		$idx = get_option( 'pinax_index', array() );
		return is_array( $idx ) ? $idx : array();
	}

	public static function exists( $id ) {
		return array_key_exists( $id, self::index() );
	}

	public static function default_settings() {
		return array(
			'title'    => '',
			'subtitle' => '',
			'note'     => '',
			'search'   => 1,
			'print'    => 1,
			'updated'  => 1,
			'width'    => 'auto', // auto | narrow | medium | full | wider
			'align'    => 'left', // left | center | right (όταν ο πίνακας είναι στενότερος από τη στήλη)
			'gap'      => 0, // κενό πριν από κάθε ενότητα (γραμμή σε όλο το πλάτος)
			'hide_title'    => 0,
			'hide_subtitle' => 0,
		);
	}

	public static function get( $id ) {
		if ( ! self::exists( $id ) ) {
			return null;
		}
		$t = get_option( 'pinax_table_' . $id );
		if ( ! is_array( $t ) ) {
			$t = array();
		}
		$t             = wp_parse_args(
			$t,
			array(
				'name'     => self::index()[ $id ],
				'settings' => array(),
				'data'     => null,
				'source'   => '',
				'updated'  => 0,
			)
		);
		$settings = (array) $t['settings'];
		if ( ! isset( $settings['width'] ) && ! empty( $settings['wide'] ) ) {
			$settings['width'] = 'wider'; // Από την έκδοση 1.2: το παλιό «Φαρδύτερος πίνακας».
		}
		$t['settings'] = wp_parse_args( $settings, self::default_settings() );
		$t['id']       = $id;
		return $t;
	}

	/**
	 * Αποθηκεύει πίνακα. Επιστρέφει false αν η βάση δεδομένων δεν τον δέχτηκε.
	 */
	public static function save( $id, $table ) {
		unset( $table['id'] );
		$table['_t'] = wp_generate_password( 12, false );
		if ( ! self::write( 'pinax_table_' . $id, $table ) ) {
			return false;
		}
		$idx        = self::index();
		$idx[ $id ] = $table['name'];
		asort( $idx, SORT_NATURAL | SORT_FLAG_CASE );
		update_option( 'pinax_index', $idx );
		return true;
	}

	/**
	 * Γράφει μια ρύθμιση και ελέγχει ότι γράφτηκε πραγματικά.
	 * Αν η βάση απορρίψει χαρακτήρες (π.χ. emoji σε παλιές βάσεις utf8), ξαναδοκιμάζει χωρίς αυτούς.
	 */
	private static function write( $name, $value ) {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			if ( 1 === $attempt ) {
				$value = self::strip_4byte( $value );
			}
			update_option( $name, $value, false );
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$back = get_option( $name );
			if ( is_array( $back ) && isset( $back['_t'] ) && $back['_t'] === $value['_t'] ) {
				return true;
			}
		}
		return false;
	}

	private static function strip_4byte( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'strip_4byte' ), $value );
		}
		return is_string( $value ) ? preg_replace( '/[\x{10000}-\x{10FFFF}]/u', '', $value ) : $value;
	}

	public static function create( $name, $id = '' ) {
		$name = trim( $name );
		$id   = self::unique_id( '' !== $id ? $id : $name );
		self::save(
			$id,
			array(
				'name'     => $name,
				'settings' => self::default_settings(),
				'data'     => null,
				'source'   => '',
				'updated'  => 0,
			)
		);
		return $id;
	}

	public static function delete( $id ) {
		$idx = self::index();
		unset( $idx[ $id ] );
		update_option( 'pinax_index', $idx );
		delete_option( 'pinax_table_' . $id );
		delete_option( 'pinax_draft_' . $id );
	}

	public static function get_draft( $id ) {
		$d = get_option( 'pinax_draft_' . $id );
		if ( ! is_array( $d ) ) {
			return null;
		}
		if ( isset( $d['packed'] ) ) {
			// Προεπισκόπηση από έκδοση πριν την 1.4.1 (άλλη μορφή): αγνοείται, ο χρήστης ξαναανεβάζει το αρχείο.
			self::delete_draft( $id );
			return null;
		}
		// Τα αρχικά δεδομένα του αρχείου αποθηκεύονται συμπιεσμένα (JSON → gzip → δεκαεξαδικό κείμενο).
		if ( isset( $d['zhex'] ) ) {
			$sheets = null;
			$hex    = is_string( $d['zhex'] ) ? $d['zhex'] : '';
			$valid  = '' !== $hex && 0 === strlen( $hex ) % 2 && strlen( $hex ) === strspn( $hex, '0123456789abcdef' );
			$bin    = $valid ? hex2bin( $hex ) : false;
			if ( false !== $bin && function_exists( 'gzuncompress' ) ) {
				$json = @gzuncompress( $bin, 64 * MB_IN_BYTES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Χαλασμένα δεδομένα: απλώς δεν υπάρχει προεπισκόπηση.
				if ( false !== $json ) {
					$sheets = json_decode( $json, true );
				}
			}
			$d['sheets'] = is_array( $sheets ) ? $sheets : array();
			unset( $d['zhex'] );
		}
		return $d;
	}

	/**
	 * Αποθηκεύει την προεπισκόπηση. Επιστρέφει false αν η βάση δεδομένων δεν τη δέχτηκε.
	 */
	public static function save_draft( $id, $draft ) {
		if ( function_exists( 'gzcompress' ) && isset( $draft['sheets'] ) ) {
			$json = wp_json_encode( $draft['sheets'] );
			$zip  = false !== $json ? gzcompress( $json, 6 ) : false;
			if ( false !== $zip ) {
				$draft['zhex'] = bin2hex( $zip );
				unset( $draft['sheets'] );
			}
		}
		$draft['_t'] = wp_generate_password( 12, false );
		return self::write( 'pinax_draft_' . $id, $draft );
	}

	public static function delete_draft( $id ) {
		delete_option( 'pinax_draft_' . $id );
	}

	public static function global_settings() {
		$g = get_option( 'pinax_global', array() );
		return wp_parse_args(
			is_array( $g ) ? $g : array(),
			array(
				'head'       => self::DEFAULT_HEAD,
				'stripe'     => self::DEFAULT_STRIPE,
				'stripe_off' => 0,
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Αναγνωριστικά (id) πινάκων                                         */
	/* ------------------------------------------------------------------ */

	/** Ελληνικά → λατινικά, για το id του shortcode. */
	public static function slugify( $text ) {
		$map  = array(
			'ου' => 'ou', 'ού' => 'ou', 'ΟΥ' => 'ou', 'Ου' => 'ou', 'αι' => 'ai', 'ει' => 'ei', 'οι' => 'oi',
			'μπ' => 'b', 'ντ' => 'nt', 'γκ' => 'gk', 'γγ' => 'ng', 'αυ' => 'av', 'ευ' => 'ev',
			'θ' => 'th', 'χ' => 'ch', 'ψ' => 'ps', 'ξ' => 'x',
			'α' => 'a', 'ά' => 'a', 'β' => 'v', 'γ' => 'g', 'δ' => 'd', 'ε' => 'e', 'έ' => 'e', 'ζ' => 'z',
			'η' => 'i', 'ή' => 'i', 'ι' => 'i', 'ί' => 'i', 'ϊ' => 'i', 'ΐ' => 'i', 'κ' => 'k', 'λ' => 'l',
			'μ' => 'm', 'ν' => 'n', 'ο' => 'o', 'ό' => 'o', 'π' => 'p', 'ρ' => 'r', 'σ' => 's', 'ς' => 's',
			'τ' => 't', 'υ' => 'y', 'ύ' => 'y', 'ϋ' => 'y', 'ΰ' => 'y', 'φ' => 'f', 'ω' => 'o', 'ώ' => 'o',
		);
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
		$text = strtr( $text, $map );
		$text = remove_accents( $text );
		$text = strtolower( preg_replace( '/[^a-z0-9]+/i', '-', $text ) );
		$text = trim( substr( $text, 0, 40 ), '-' );
		return '' !== $text ? $text : 'pinakas';
	}

	public static function unique_id( $text ) {
		$base = self::slugify( $text );
		$id   = $base;
		$n    = 2;
		while ( self::exists( $id ) ) {
			$id = $base . '-' . $n++;
		}
		return $id;
	}

	/**
	 * Σελίδες/άρθρα που έχουν το shortcode του πίνακα στο κείμενό τους.
	 *
	 * @return array Αντικείμενα με ID, post_title, post_status.
	 */
	public static function used_in( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_status, post_content FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type <> 'revision' AND post_status IN ('publish','private','draft','pending','future') ORDER BY ID LIMIT 200", '%' . $wpdb->esc_like( '[pinakas' ) . '%' ) );
		$out   = array();
		foreach ( (array) $posts as $p ) {
			if ( preg_match( '/\[pinakas\s[^\]]*id\s*=\s*["\']?' . preg_quote( $id, '/' ) . '(?=["\'\s\]\/])/i', $p->post_content ) ) {
				unset( $p->post_content );
				$out[] = $p;
			}
		}
		return $out;
	}

	/** Επιτρεπτό id (για ό,τι έρχεται από URL/shortcode). */
	public static function clean_id( $id ) {
		return substr( preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $id ) ), 0, 48 );
	}
}
