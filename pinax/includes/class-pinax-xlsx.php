<?php
/**
 * Ανάγνωση Excel (.xlsx): τιμές όπως εμφανίζονται στο Excel, χρώματα, έντονα, στοίχιση, συγχωνεύσεις.
 *
 * @package Pinax
 */

defined( 'ABSPATH' ) || exit;

class Pinax_Xlsx {

	/** Προεπιλεγμένη παλέτα «indexed» χρωμάτων του Excel (0–63). */
	private static $indexed = array(
		'000000', 'FFFFFF', 'FF0000', '00FF00', '0000FF', 'FFFF00', 'FF00FF', '00FFFF',
		'000000', 'FFFFFF', 'FF0000', '00FF00', '0000FF', 'FFFF00', 'FF00FF', '00FFFF',
		'800000', '008000', '000080', '808000', '800080', '008080', 'C0C0C0', '808080',
		'9999FF', '993366', 'FFFFCC', 'CCFFFF', '660066', 'FF8080', '0066CC', 'CCCCFF',
		'000080', 'FF00FF', 'FFFF00', '00FFFF', '800080', '800000', '008080', '0000FF',
		'00CCFF', 'CCFFFF', 'CCFFCC', 'FFFF99', '99CCFF', 'FF99CC', 'CC99FF', 'FFCC99',
		'3366FF', '33CCCC', '99CC00', 'FFCC00', 'FF9900', 'FF6600', '666699', '969696',
		'003366', '339966', '003300', '333300', '993300', '993366', '333399', '333333',
	);

	/** Ενσωματωμένες μορφές αριθμών του Excel που χρειαζόμαστε. */
	private static $builtin = array(
		0  => 'General',
		1  => '0',
		2  => '0.00',
		3  => '#,##0',
		4  => '#,##0.00',
		9  => '0%',
		10 => '0.00%',
		11 => '0.00E+00',
		12 => '# ?/?',
		13 => '# ??/??',
		14 => 'dd/mm/yyyy',
		15 => 'd-mmm-yy',
		16 => 'd-mmm',
		17 => 'mmm-yy',
		18 => 'h:mm AM/PM',
		19 => 'h:mm:ss AM/PM',
		20 => 'h:mm',
		21 => 'h:mm:ss',
		22 => 'dd/mm/yyyy h:mm',
		37 => '#,##0 ;(#,##0)',
		38 => '#,##0 ;[Red](#,##0)',
		39 => '#,##0.00;(#,##0.00)',
		40 => '#,##0.00;[Red](#,##0.00)',
		45 => 'mm:ss',
		46 => '[h]:mm:ss',
		47 => 'mmss.0',
		48 => '##0.0E+0',
		49 => '@',
	);

	/**
	 * @return array|WP_Error Φύλλο (δείτε Pinax_Reader).
	 */
	public static function read( $path ) {
		$zip = Pinax_Reader::open_zip( $path, 'xl/workbook.xml' );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}

		$shared = self::shared_strings( $zip );
		if ( is_wp_error( $shared ) ) {
			$zip->close();
			return $shared;
		}
		$theme  = self::theme_colors( $zip );
		$styles = self::styles( $zip, $theme );
		$wb     = self::workbook_info( $zip );
		$xml    = '' !== $wb['path'] ? Pinax_Reader::zip_xml( $zip, $wb['path'] ) : false;
		$links  = '' !== $wb['path'] ? self::sheet_link_targets( $zip, $wb['path'] ) : array();
		$zip->close();
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}

		$doc = Pinax_Reader::load_xml( $xml );
		unset( $xml );
		if ( ! $doc ) {
			return new WP_Error( 'pinax_sheet', 'Δεν βρέθηκε ή δεν διαβάζεται το φύλλο του Excel.' );
		}
		self::$date1904 = $wb['date1904'];

		// Κρυφές στήλες (π.χ. βοηθητικές) δεν εμφανίζονται.
		$hidden_cols = array();
		foreach ( self::find( $doc->documentElement, 'col' ) as $col ) {
			if ( in_array( $col->getAttribute( 'hidden' ), array( '1', 'true' ), true ) ) {
				$min = max( 1, (int) $col->getAttribute( 'min' ) );
				$max = min( Pinax_Reader::MAX_COLS, (int) $col->getAttribute( 'max' ) );
				for ( $i = $min; $i <= $max; $i++ ) {
					$hidden_cols[ $i - 1 ] = true;
				}
			}
		}

		$grid        = array();
		$merges      = array();
		$row_no      = 0;
		$hidden_rows = 0;
		$hidden_data = array(); // κρυφές στήλες που είχαν κείμενο
		$fill_only   = array(); // κενά κελιά με χρώμα
		$filled      = 0;
		$more_rows   = false;
		$more_cols   = false;

		foreach ( self::find( $doc->documentElement, 'sheetData' ) as $sheet_data ) {
			foreach ( self::kids( $sheet_data, 'row' ) as $row ) {
				$r      = $row->hasAttribute( 'r' ) ? (int) $row->getAttribute( 'r' ) - 1 : $row_no;
				$row_no = $r + 1;
				if ( $r >= Pinax_Reader::MAX_ROWS ) {
					foreach ( self::kids( $row, 'c' ) as $c ) {
						if ( self::has_value( $c ) ) {
							$more_rows = true;
							break 2;
						}
					}
					continue;
				}
				$row_hidden = in_array( $row->getAttribute( 'hidden' ), array( '1', 'true' ), true );
				$col_no     = 0;
				$row_has    = false;
				foreach ( self::kids( $row, 'c' ) as $c ) {
					$col    = $c->hasAttribute( 'r' ) ? self::col_index( $c->getAttribute( 'r' ) ) : $col_no;
					$col_no = $col + 1;
					if ( $col >= Pinax_Reader::MAX_COLS ) {
						$more_cols = $more_cols || self::has_value( $c );
						continue;
					}
					$style = $styles[ (int) $c->getAttribute( 's' ) ] ?? array( 'fmt' => 'General', 'fill' => '', 'b' => 0, 'a' => '' );
					$value = Pinax_Reader::clean( self::cell_value( $c, $shared, $style['fmt'] ) );
					if ( '' === $value ) {
						// Κενό κελί: κρατάμε μόνο το χρώμα του (αν έχει), σε ελαφριά μορφή.
						if ( '' !== $style['fill'] && ! $row_hidden && ! isset( $hidden_cols[ $col ] ) ) {
							$fill_only[ $r ][ $col ] = $style['fill'];
						}
						continue;
					}
					if ( $row_hidden || isset( $hidden_cols[ $col ] ) ) {
						if ( '' !== $value ) {
							if ( $row_hidden ) {
								$row_has = true;
							} else {
								$hidden_data[ $col ] = true;
							}
						}
						continue;
					}
					if ( '' !== $value && ++$filled > Pinax_Reader::MAX_CELLS ) {
						return new WP_Error( 'pinax_big', Pinax_Reader::TOO_BIG );
					}
					// Κρυφές γραμμές αφήνουν κενό, που η ανάλυση αγνοεί.
					$grid[ $r ][ $col ] = Pinax_Reader::cell( $value, $style['fill'], $style['b'], $style['a'], self::formula_link( $c ) );
				}
				if ( $row_hidden && $row_has ) {
					++$hidden_rows;
				}
			}
		}

		// Σύνδεσμοι του Excel (Εισαγωγή → Σύνδεση): ισχύουν για τα κελιά που έχουν κείμενο.
		foreach ( self::find( $doc->documentElement, 'hyperlink' ) as $hl ) {
			$rid = '';
			foreach ( $hl->attributes as $attr ) {
				if ( 'id' === $attr->localName && $attr->namespaceURI ) {
					$rid = $attr->value;
				}
			}
			$href = isset( $links[ $rid ] ) ? Pinax_Reader::link_with_anchor( $links[ $rid ], $hl->getAttribute( 'location' ) ) : '';
			if ( '' === $href || ! preg_match( '/^\$?([A-Z]+)\$?(\d+)(?::\$?([A-Z]+)\$?(\d+))?$/i', $hl->getAttribute( 'ref' ), $mm ) ) {
				continue;
			}
			$r1 = (int) $mm[2] - 1;
			$c1 = self::col_index( $mm[1] );
			$r2 = isset( $mm[4] ) ? min( (int) $mm[4] - 1, $r1 + 200 ) : $r1;
			$c2 = isset( $mm[3] ) ? min( self::col_index( $mm[3] ), $c1 + 60 ) : $c1;
			for ( $y = $r1; $y <= $r2; $y++ ) {
				for ( $x = $c1; $x <= $c2; $x++ ) {
					if ( isset( $grid[ $y ][ $x ] ) && '' !== $grid[ $y ][ $x ]['v'] ) {
						$grid[ $y ][ $x ]['h'] = $href;
					}
				}
			}
		}

		foreach ( self::find( $doc->documentElement, 'mergeCell' ) as $m ) {
			if ( preg_match( '/^\$?([A-Z]+)\$?(\d+):\$?([A-Z]+)\$?(\d+)$/i', $m->getAttribute( 'ref' ), $mm ) ) {
				$r1 = (int) $mm[2] - 1;
				$r2 = (int) $mm[4] - 1;
				$c1 = self::col_index( $mm[1] );
				$c2 = self::col_index( $mm[3] );
				if ( $r1 < Pinax_Reader::MAX_ROWS && $c1 < Pinax_Reader::MAX_COLS ) {
					$merges[] = array( $r1, $c1, min( $r2, Pinax_Reader::MAX_ROWS - 1 ), min( $c2, Pinax_Reader::MAX_COLS - 1 ) );
				}
			}
		}

		// Κενά χρωματισμένα κελιά μόνο μέσα στα όρια του πίνακα (όχι ολόκληρες χρωματισμένες γραμμές/στήλες).
		$max_r = $grid ? max( array_keys( $grid ) ) : -1;
		$max_c = -1;
		foreach ( $grid as $cells_row ) {
			$max_c = max( $max_c, max( array_keys( $cells_row ) ) );
		}
		foreach ( $fill_only as $r => $cols_fill ) {
			if ( $r > $max_r ) {
				continue;
			}
			foreach ( $cols_fill as $c => $fill ) {
				if ( $c <= $max_c && ! isset( $grid[ $r ][ $c ] ) ) {
					$grid[ $r ][ $c ] = Pinax_Reader::cell( '', $fill );
				}
			}
		}
		unset( $fill_only );

		$notes = Pinax_Reader::limit_notes( $more_rows, $more_cols );
		if ( $hidden_rows ) {
			$notes[] = sprintf( 'Παραλείφθηκαν %d κρυφές γραμμές του Excel.', $hidden_rows );
		}
		if ( $hidden_data ) {
			$notes[] = sprintf( 'Παραλείφθηκαν %d κρυφές στήλες του Excel.', count( $hidden_data ) );
		}

		return array(
			'grid'   => $grid,
			'merges' => $merges,
			'name'   => $wb['name'],
			'notes'  => $notes,
		);
	}

	/**
	 * Οι εξωτερικοί σύνδεσμοι του φύλλου (r:id => διεύθυνση), από το xl/worksheets/_rels/sheetN.xml.rels.
	 *
	 * @param ZipArchive $zip  Το αρχείο.
	 * @param string     $path Η διαδρομή του φύλλου, π.χ. xl/worksheets/sheet1.xml.
	 * @return array
	 */
	private static function sheet_link_targets( $zip, $path ) {
		$rels_path = dirname( $path ) . '/_rels/' . basename( $path ) . '.rels';
		$xml       = Pinax_Reader::zip_xml( $zip, $rels_path );
		$rels      = ( is_string( $xml ) && '' !== $xml ) ? Pinax_Reader::load_xml( $xml ) : null;
		$out       = array();
		if ( $rels ) {
			foreach ( self::find( $rels->documentElement, 'Relationship' ) as $rel ) {
				if ( 'External' === $rel->getAttribute( 'TargetMode' ) && '/hyperlink' === substr( $rel->getAttribute( 'Type' ), -10 ) ) {
					$out[ $rel->getAttribute( 'Id' ) ] = $rel->getAttribute( 'Target' );
				}
			}
		}
		return $out;
	}

	/** Σύνδεσμος από τύπο =HYPERLINK("διεύθυνση"; …), όταν η διεύθυνση είναι γραμμένη μέσα στον τύπο. */
	private static function formula_link( $c ) {
		$f = self::kid( $c, 'f' );
		if ( $f && preg_match( '/^\s*HYPERLINK\(\s*"([^"]+)"/i', $f->textContent, $m ) ) {
			return Pinax_Reader::link( $m[1] );
		}
		return '';
	}

	/** Αν το βιβλίο εργασίας μετρά ημερομηνίες από το 1904 (παλιά Excel για Mac). */
	private static $date1904 = false;

	/* ------------------------------------------------------------------ */
	/* Βοηθητικά XML                                                      */
	/* ------------------------------------------------------------------ */

	/** Άμεσα παιδιά με το συγκεκριμένο τοπικό όνομα. */
	private static function kids( $node, $name ) {
		$out = array();
		if ( $node ) {
			foreach ( $node->childNodes as $ch ) {
				if ( XML_ELEMENT_NODE === $ch->nodeType && $ch->localName === $name ) {
					$out[] = $ch;
				}
			}
		}
		return $out;
	}

	private static function kid( $node, $name ) {
		$k = self::kids( $node, $name );
		return $k ? $k[0] : null;
	}

	/** Αν ένα κελί έχει τιμή (όχι μόνο μορφοποίηση). */
	private static function has_value( $c ) {
		$v = self::kid( $c, 'v' );
		return ( $v && '' !== $v->textContent ) || null !== self::kid( $c, 'is' );
	}

	/** Όλοι οι απόγονοι με το συγκεκριμένο τοπικό όνομα (ανεξαρτήτως namespace). */
	private static function find( $node, $name ) {
		return $node ? iterator_to_array( $node->getElementsByTagNameNS( '*', $name ) ) : array();
	}

	private static function col_index( $ref ) {
		$letters = preg_replace( '/[^A-Z]/', '', strtoupper( $ref ) );
		$n       = 0;
		$len     = strlen( $letters );
		for ( $i = 0; $i < $len; $i++ ) {
			$n = $n * 26 + ( ord( $letters[ $i ] ) - 64 );
		}
		return max( 0, $n - 1 );
	}

	/** Κείμενο ενός <si> ή <is> (απλό ή με μορφοποιημένα τμήματα, χωρίς φωνητικά). */
	private static function rich_text( $node ) {
		$out = '';
		foreach ( $node->childNodes as $ch ) {
			if ( XML_ELEMENT_NODE !== $ch->nodeType ) {
				continue;
			}
			if ( 't' === $ch->localName ) {
				$out .= $ch->textContent;
			} elseif ( 'r' === $ch->localName ) {
				foreach ( self::kids( $ch, 't' ) as $t ) {
					$out .= $t->textContent;
				}
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Δομή βιβλίου εργασίας                                              */
	/* ------------------------------------------------------------------ */

	private static function shared_strings( $zip ) {
		$out = array();
		$xml = Pinax_Reader::zip_xml( $zip, 'xl/sharedStrings.xml' );
		if ( is_wp_error( $xml ) ) {
			return $xml;
		}
		$doc = Pinax_Reader::load_xml( $xml );
		if ( $doc ) {
			foreach ( self::kids( $doc->documentElement, 'si' ) as $si ) {
				$out[] = self::rich_text( $si );
			}
		}
		return $out;
	}

	/**
	 * Το πρώτο ορατό φύλλο (διαδρομή, όνομα) και αν οι ημερομηνίες μετρούν από το 1904.
	 */
	private static function workbook_info( $zip ) {
		$info = array(
			'path'     => '',
			'name'     => '',
			'date1904' => false,
		);
		$wb   = Pinax_Reader::load_xml( $zip->getFromName( 'xl/workbook.xml' ) );
		$rels = Pinax_Reader::load_xml( $zip->getFromName( 'xl/_rels/workbook.xml.rels' ) );
		if ( $wb ) {
			foreach ( self::find( $wb->documentElement, 'workbookPr' ) as $pr ) {
				$info['date1904'] = in_array( $pr->getAttribute( 'date1904' ), array( '1', 'true' ), true );
			}
		}
		if ( $wb && $rels ) {
			$targets = array();
			foreach ( self::find( $rels->documentElement, 'Relationship' ) as $rel ) {
				$targets[ $rel->getAttribute( 'Id' ) ] = $rel->getAttribute( 'Target' );
			}
			foreach ( self::find( $wb->documentElement, 'sheet' ) as $sheet ) {
				if ( in_array( $sheet->getAttribute( 'state' ), array( 'hidden', 'veryHidden' ), true ) ) {
					continue;
				}
				$rid = '';
				foreach ( $sheet->attributes as $attr ) {
					if ( 'id' === $attr->localName && $attr->namespaceURI ) {
						$rid = $attr->value;
					}
				}
				if ( isset( $targets[ $rid ] ) ) {
					$target       = $targets[ $rid ];
					$target       = ( 0 === strpos( $target, '/' ) ) ? ltrim( $target, '/' ) : 'xl/' . $target;
					$info['path'] = str_replace( '/./', '/', $target );
					$info['name'] = $sheet->getAttribute( 'name' );
					return $info;
				}
			}
		}
		if ( false !== $zip->locateName( 'xl/worksheets/sheet1.xml' ) ) {
			$info['path'] = 'xl/worksheets/sheet1.xml';
		}
		return $info;
	}

	/** Χρώματα του θέματος με τη σειρά που τα αριθμεί το Excel. */
	private static function theme_colors( $zip ) {
		$defaults = array( 'FFFFFF', '000000', 'E7E6E6', '44546A', '4472C4', 'ED7D31', 'A5A5A5', 'FFC000', '5B9BD5', '70AD47', '0563C1', '954F72' );
		$doc      = Pinax_Reader::load_xml( $zip->getFromName( 'xl/theme/theme1.xml' ) );
		if ( ! $doc ) {
			return $defaults;
		}
		$scheme = self::find( $doc->documentElement, 'clrScheme' );
		if ( ! $scheme ) {
			return $defaults;
		}
		$by_name = array();
		foreach ( $scheme[0]->childNodes as $el ) {
			if ( XML_ELEMENT_NODE !== $el->nodeType ) {
				continue;
			}
			$val = '';
			foreach ( $el->childNodes as $c ) {
				if ( XML_ELEMENT_NODE !== $c->nodeType ) {
					continue;
				}
				if ( 'srgbClr' === $c->localName ) {
					$val = $c->getAttribute( 'val' );
				} elseif ( 'sysClr' === $c->localName ) {
					$val = $c->getAttribute( 'lastClr' );
				}
			}
			$by_name[ $el->localName ] = Pinax_Reader::hex( $val );
		}
		$order = array( 'lt1', 'dk1', 'lt2', 'dk2', 'accent1', 'accent2', 'accent3', 'accent4', 'accent5', 'accent6', 'hlink', 'folHlink' );
		$out   = array();
		foreach ( $order as $i => $name ) {
			$out[ $i ] = ! empty( $by_name[ $name ] ) ? $by_name[ $name ] : $defaults[ $i ];
		}
		return $out;
	}

	/** Μορφή κάθε στυλ κελιού (cellXfs): μορφή αριθμού, γέμισμα, έντονα, στοίχιση. */
	private static function styles( $zip, $theme ) {
		$doc = Pinax_Reader::load_xml( Pinax_Reader::zip_xml( $zip, 'xl/styles.xml' ) );
		if ( ! $doc ) {
			return array();
		}
		$root = $doc->documentElement;

		$fmts = self::$builtin;
		foreach ( self::find( $root, 'numFmt' ) as $nf ) {
			$fmts[ (int) $nf->getAttribute( 'numFmtId' ) ] = $nf->getAttribute( 'formatCode' );
		}

		$fonts = array();
		$fnode = self::kid( $root, 'fonts' );
		foreach ( self::kids( $fnode, 'font' ) as $font ) {
			$b       = self::kid( $font, 'b' );
			$fonts[] = ( $b && ! in_array( $b->getAttribute( 'val' ), array( '0', 'false' ), true ) ) ? 1 : 0;
		}

		$fills = array();
		$flnode = self::kid( $root, 'fills' );
		foreach ( self::kids( $flnode, 'fill' ) as $fill ) {
			$color = '';
			$pf    = self::kid( $fill, 'patternFill' );
			if ( $pf ) {
				$type = $pf->getAttribute( 'patternType' );
				if ( '' !== $type && 'none' !== $type ) {
					$fg    = self::kid( $pf, 'fgColor' );
					$color = $fg ? self::color( $fg, $theme ) : '';
					if ( '' === $color && 'solid' !== $type ) {
						$bg    = self::kid( $pf, 'bgColor' );
						$color = $bg ? self::color( $bg, $theme ) : '';
					}
				}
			}
			$fills[] = $color;
		}

		$out = array();
		$xfs = self::kid( $root, 'cellXfs' );
		foreach ( self::kids( $xfs, 'xf' ) as $xf ) {
			$align = '';
			$al    = self::kid( $xf, 'alignment' );
			if ( $al ) {
				$h = $al->getAttribute( 'horizontal' );
				if ( in_array( $h, array( 'center', 'centerContinuous' ), true ) ) {
					$align = 'center';
				} elseif ( 'right' === $h ) {
					$align = 'right';
				} elseif ( 'left' === $h ) {
					$align = 'left';
				}
			}
			$fmt_id = (int) $xf->getAttribute( 'numFmtId' );
			$out[]  = array(
				'fmt'  => isset( $fmts[ $fmt_id ] ) ? $fmts[ $fmt_id ] : 'General',
				'fill' => $fills[ (int) $xf->getAttribute( 'fillId' ) ] ?? '',
				'b'    => $fonts[ (int) $xf->getAttribute( 'fontId' ) ] ?? 0,
				'a'    => $align,
			);
		}
		return $out;
	}

	/** Χρώμα από <fgColor rgb|theme|indexed tint>. */
	private static function color( $el, $theme ) {
		$hex = '';
		if ( $el->hasAttribute( 'rgb' ) ) {
			$hex = Pinax_Reader::hex( $el->getAttribute( 'rgb' ) );
		} elseif ( $el->hasAttribute( 'theme' ) ) {
			$hex = $theme[ (int) $el->getAttribute( 'theme' ) ] ?? '';
		} elseif ( $el->hasAttribute( 'indexed' ) ) {
			$hex = self::$indexed[ (int) $el->getAttribute( 'indexed' ) ] ?? ''; // 64 = «αυτόματο» → κενό.
		}
		if ( '' !== $hex && $el->hasAttribute( 'tint' ) ) {
			$hex = Pinax_Color::tint( $hex, (float) $el->getAttribute( 'tint' ) );
		}
		return $hex;
	}

	/* ------------------------------------------------------------------ */
	/* Τιμές κελιών                                                       */
	/* ------------------------------------------------------------------ */

	private static function cell_value( $c, $shared, $fmt ) {
		$type = $c->getAttribute( 't' );
		$v    = self::kid( $c, 'v' );
		$raw  = $v ? $v->textContent : '';

		switch ( $type ) {
			case 's':
				return $shared[ (int) $raw ] ?? '';
			case 'inlineStr':
				$is = self::kid( $c, 'is' );
				return $is ? self::rich_text( $is ) : '';
			case 'str':
				return $raw;
			case 'b':
				return '1' === $raw ? 'ΑΛΗΘΕΣ' : 'ΨΕΥΔΕΣ';
			case 'e':
				return '';
			case 'd':
				$ts = strtotime( $raw );
				return $ts ? gmdate( 'd/m/Y', $ts ) : $raw;
		}
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return $raw;
		}
		return self::format_number( (float) $raw, $fmt );
	}

	/**
	 * Μορφοποιεί αριθμό όπως το Excel (απλοποιημένα, με ελληνικές συμβάσεις).
	 */
	public static function format_number( $num, $code ) {
		$code = (string) $code;
		if ( '' === $code || 'General' === $code || '@' === $code ) {
			return self::general( $num );
		}
		// Πρώτο τμήμα (θετικοί αριθμοί). Για αρνητικούς, το δεύτερο αν υπάρχει.
		$sections = self::split_sections( $code );
		$section  = $sections[0];
		$negative = $num < 0;
		$original = $num;
		if ( $negative && isset( $sections[1] ) && '' !== trim( $sections[1] ) ) {
			$section = $sections[1];
			$num     = abs( $num );
			$negative = false; // Το τμήμα αρνητικών έχει δική του σήμανση (π.χ. παρενθέσεις).
		}

		// Αφαιρούμε κείμενο σε εισαγωγικά, χαρακτήρες διαφυγής και [χρώματα/locale] για τον έλεγχο.
		$plain = preg_replace( '/"[^"]*"|\\\\.|_.|\*./u', '', $section );
		$plain = preg_replace( '/\[(?!h\]|hh\]|m\]|mm\]|s\]|ss\])[^\]]*\]/i', '', $plain );
		$lower = strtolower( str_ireplace( 'general', '', $plain ) );

		$elapsed  = (bool) preg_match( '/\[(?:h+|m+|s+)\]/', $lower );
		$has_time = (bool) preg_match( '/[hs]/', $lower );
		$has_date = ! $elapsed && ( preg_match( '/[dy]|mmm/', $lower ) || ( ! $has_time && false !== strpos( $lower, 'm' ) ) );

		if ( $has_date ) {
			// Ημερομηνίες με όνομα ημέρας/μήνα ή χωρίς ημέρα/μήνα/έτος («Δευτέρα», «Σεπτέμβριος 2026», «14/9»)
			// εμφανίζονται όπως στο Excel. Οι υπόλοιπες, πάντα με την ελληνική σειρά 14/09/2026.
			$dmy = false !== strpos( $lower, 'd' ) && false !== strpos( $lower, 'm' ) && false !== strpos( $lower, 'y' );
			if ( ! $dmy || preg_match( '/ddd|mmm/', $lower ) ) {
				return self::format_date_pattern( $num, $section );
			}
		}
		if ( $has_date || $has_time ) {
			return self::format_datetime( $num, $has_date, $has_time, false !== strpos( $lower, 's' ), (bool) preg_match( '/\[h+\]/', $lower ), false !== strpos( $lower, 'hh' ) );
		}

		// Κλάσματα και επιστημονική μορφή: ο αριθμός ως έχει.
		if ( preg_match( '#[0\#?]\s*/\s*[0-9\#?]|[0\#?]e[+\-]#', $lower ) ) {
			return self::general( $original );
		}

		if ( preg_match( '/[0#?]/', $plain ) ) {
			list( $prefix, $suffix, $thousands ) = self::affixes( $section );
			if ( false !== strpos( $plain, '%' ) ) {
				$num *= 100;
			}
			$num     /= pow( 1000, $thousands );
			$dec      = self::decimals( $plain );
			$grouping = (bool) preg_match( '/[0#?],[0#?]/', $plain );
			$out      = self::number( abs( $num ), $dec, $grouping );
			// Αρχικά μηδενικά: η μορφή 00000 δείχνει το 123 ως 00123.
			$zeros = substr_count( explode( '.', $plain )[0], '0' );
			if ( ! $grouping && $zeros > 1 ) {
				$parts    = explode( ',', $out );
				$parts[0] = str_pad( $parts[0], $zeros, '0', STR_PAD_LEFT );
				$out      = implode( ',', $parts );
			}
			// Αρνητικός: μπαίνει «-», εκτός αν η μορφή έχει δική της σήμανση (- ή παρένθεση).
			if ( $original < 0 && false === strpbrk( $prefix . $suffix, '-(' ) && preg_match( '/[1-9]/', $out ) ) {
				$prefix = '-' . $prefix;
			}
			return $prefix . $out . $suffix;
		}

		return self::general( $original );
	}

	/**
	 * Το κείμενο της μορφής πριν και μετά τον αριθμό (π.χ. « €», «%», παρενθέσεις),
	 * και πόσα κόμματα «χιλιάδων» ακολουθούν τον αριθμό (κάθε κόμμα διαιρεί με το 1000).
	 *
	 * @return array( πριν, μετά, κόμματα )
	 */
	private static function affixes( $section ) {
		$prefix = '';
		$suffix = '';
		$commas = 0;
		$seen   = false;
		if ( ! preg_match_all( '/"([^"]*)"|\\\\(.)|_.|\*.|\[([^\]]*)\]|(.)/us', $section, $m, PREG_SET_ORDER ) ) {
			return array( '', '', 0 );
		}
		foreach ( $m as $t ) {
			$raw = isset( $t[4] ) ? $t[4] : '';
			if ( '' !== $raw && false !== strpos( '0#?', $raw ) ) {
				$seen   = true;
				$suffix = ''; // Ό,τι ήταν ανάμεσα σε ψηφία δεν είναι κατάληξη.
				$commas = 0;
				continue;
			}
			if ( $seen && ',' === $raw && '' === $suffix ) {
				++$commas;
				continue;
			}
			if ( $seen && '.' === $raw && '' === $suffix ) {
				continue;
			}
			$text = '';
			if ( '' !== $raw ) {
				$text = $raw;
			} elseif ( isset( $t[3] ) && '' !== $t[3] ) {
				// [$€-408] → €. Χρώματα και συνθήκες αγνοούνται.
				$text = '$' === $t[3][0] ? explode( '-', substr( $t[3], 1 ) )[0] : '';
			} elseif ( isset( $t[2] ) && '' !== $t[2] ) {
				$text = $t[2];
			} elseif ( isset( $t[1] ) ) {
				$text = $t[1];
			}
			if ( $seen ) {
				$suffix .= $text;
			} else {
				$prefix .= $text;
			}
		}
		return array( $prefix, $suffix, $commas );
	}

	private static $days      = array( 'Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο' );
	private static $days_abbr = array( 'Κυρ', 'Δευ', 'Τρι', 'Τετ', 'Πεμ', 'Παρ', 'Σαβ' );
	private static $months    = array( 'Ιανουάριος', 'Φεβρουάριος', 'Μάρτιος', 'Απρίλιος', 'Μάιος', 'Ιούνιος', 'Ιούλιος', 'Αύγουστος', 'Σεπτέμβριος', 'Οκτώβριος', 'Νοέμβριος', 'Δεκέμβριος' );
	private static $months_of = array( 'Ιανουαρίου', 'Φεβρουαρίου', 'Μαρτίου', 'Απριλίου', 'Μαΐου', 'Ιουνίου', 'Ιουλίου', 'Αυγούστου', 'Σεπτεμβρίου', 'Οκτωβρίου', 'Νοεμβρίου', 'Δεκεμβρίου' );
	private static $mon_abbr  = array( 'Ιαν', 'Φεβ', 'Μαρ', 'Απρ', 'Μαΐ', 'Ιουν', 'Ιουλ', 'Αυγ', 'Σεπ', 'Οκτ', 'Νοε', 'Δεκ' );

	/** Ημερομηνία ακριβώς με τη μορφή του κελιού, με ελληνικά ονόματα ημερών και μηνών. */
	private static function format_date_pattern( $num, $section ) {
		if ( false !== stripos( $section, '[$-F800]' ) || false !== stripos( $section, '[$-x-sysdate]' ) ) {
			$section = 'dddd, d mmmm yyyy'; // «Μεγάλη ημερομηνία» των Windows.
		}
		$ts = self::timestamp( $num );
		$n  = (int) gmdate( 'n', $ts ) - 1;
		$w  = (int) gmdate( 'w', $ts );
		preg_match_all( '/"([^"]*)"|\\\\(.)|_.|\*.|\[[^\]]*\]|am\/pm|a\/p|d+|m+|y+|h+|s+|./uis', $section, $m, PREG_SET_ORDER );
		$tokens = array();
		foreach ( $m as $t ) {
			$tokens[] = strtolower( $t[0] );
		}
		$has_day = (bool) preg_grep( '/^d{1,2}$/', $tokens );
		$out     = '';
		$prev    = '';
		foreach ( $m as $i => $t ) {
			$k = $tokens[ $i ];
			if ( isset( $t[2] ) && '' !== $t[2] ) {
				$out .= $t[2];
			} elseif ( '"' === $k[0] ) {
				$out .= isset( $t[1] ) ? $t[1] : '';
			} elseif ( preg_match( '/^d+$/', $k ) ) {
				$out .= array( 1 => gmdate( 'j', $ts ), 2 => gmdate( 'd', $ts ), 3 => self::$days_abbr[ $w ] )[ strlen( $k ) ] ?? self::$days[ $w ];
				$prev = 'd';
			} elseif ( preg_match( '/^m+$/', $k ) ) {
				$next = '';
				for ( $j = $i + 1; isset( $tokens[ $j ] ); $j++ ) {
					if ( preg_match( '/^([dmyhs])\1*$/', $tokens[ $j ] ) ) {
						$next = $tokens[ $j ][0];
						break;
					}
				}
				if ( strlen( $k ) <= 2 && ( 'h' === $prev || 's' === $next ) ) {
					$out .= gmdate( 'i', $ts ); // Λεπτά.
				} elseif ( 1 === strlen( $k ) ) {
					$out .= $n + 1;
				} elseif ( 2 === strlen( $k ) ) {
					$out .= sprintf( '%02d', $n + 1 );
				} elseif ( 3 === strlen( $k ) ) {
					$out .= self::$mon_abbr[ $n ];
				} elseif ( 5 === strlen( $k ) ) {
					$out .= mb_substr( self::$months[ $n ], 0, 1 );
				} else {
					$out .= $has_day ? self::$months_of[ $n ] : self::$months[ $n ];
				}
				$prev = 'm';
			} elseif ( preg_match( '/^y+$/', $k ) ) {
				$out .= gmdate( strlen( $k ) <= 2 ? 'y' : 'Y', $ts );
				$prev = 'y';
			} elseif ( preg_match( '/^h+$/', $k ) ) {
				$out .= gmdate( strlen( $k ) >= 2 ? 'H' : 'G', $ts );
				$prev = 'h';
			} elseif ( preg_match( '/^s+$/', $k ) ) {
				$out .= gmdate( 's', $ts );
				$prev = 's';
			} elseif ( in_array( $k, array( 'am/pm', 'a/p' ), true ) || in_array( $k[0], array( '[', '_', '*' ), true ) || '@' === $k ) {
				continue; // Ώρες πάντα σε 24ωρη μορφή. Τα υπόλοιπα δεν εμφανίζονται.
			} else {
				$out .= $t[0];
			}
		}
		return trim( $out );
	}

	private static function split_sections( $code ) {
		$out = array();
		$buf = '';
		$q   = false;
		$len = strlen( $code );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $code[ $i ];
			if ( '"' === $ch ) {
				$q = ! $q;
			}
			if ( ';' === $ch && ! $q ) {
				$out[] = $buf;
				$buf   = '';
				continue;
			}
			$buf .= $ch;
		}
		$out[] = $buf;
		return $out;
	}

	private static function decimals( $plain ) {
		if ( preg_match( '/\.([0#?]+)/', $plain, $m ) ) {
			return strlen( $m[1] );
		}
		return 0;
	}

	private static function number( $num, $dec, $grouping ) {
		return number_format( $num, $dec, ',', $grouping ? '.' : '' );
	}

	/** «Γενική» μορφή: ακέραιοι ως έχουν, δεκαδικοί με κόμμα, χωρίς θόρυβο κινητής υποδιαστολής. */
	private static function general( $num ) {
		if ( floor( $num ) === $num && abs( $num ) < 1e15 ) {
			return (string) (int) $num;
		}
		$s = rtrim( rtrim( sprintf( '%.10F', round( $num, 10 ) ), '0' ), '.' );
		return str_replace( '.', ',', $s );
	}

	/** Αριθμός ημερομηνίας του Excel → χρονοσφραγίδα UTC. */
	private static function timestamp( $num ) {
		if ( self::$date1904 ) {
			$num += 1462; // Διαφορά συστήματος 1904 από 1900.
		}
		$days = (int) floor( $num );
		$secs = (int) round( ( $num - $days ) * 86400 );
		// Το Excel μετρά από 30/12/1899 (με το γνωστό «λάθος» του 1900, που δεν επηρεάζει ημερομηνίες μετά τον Μάρτιο 1900).
		return ( $days - 25569 ) * 86400 + $secs;
	}

	private static function format_datetime( $num, $has_date, $has_time, $seconds, $elapsed, $two_digit_hour = false ) {
		if ( $elapsed ) {
			$total = (int) round( $num * 86400 );
			$h     = intdiv( $total, 3600 );
			$m     = intdiv( $total % 3600, 60 );
			$s     = $total % 60;
			return $seconds ? sprintf( '%d:%02d:%02d', $h, $m, $s ) : sprintf( '%d:%02d', $h, $m );
		}
		$ts   = self::timestamp( $num );
		$hour = $two_digit_hour ? 'H' : 'G';
		$time = $seconds ? $hour . ':i:s' : $hour . ':i';
		if ( $has_date && $has_time ) {
			return gmdate( 'd/m/Y ' . $time, $ts );
		}
		if ( $has_date ) {
			return gmdate( 'd/m/Y', $ts );
		}
		return gmdate( $time, $ts );
	}
}
