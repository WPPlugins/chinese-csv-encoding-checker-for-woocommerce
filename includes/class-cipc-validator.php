<?php
/**
 * Core CSV validation logic.
 *
 * This class intentionally has no WordPress dependencies so it can be
 * unit-tested standalone with the PHP CLI. It only reads the CSV content
 * it is given: it never imports, modifies products, stores data, or makes
 * network calls.
 *
 * @package Csv_Import_Preflight_Checker_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates a WooCommerce product CSV before import.
 */
class CIPC_Validator {

	const MAX_ROWS   = 50000;
	const MAX_ISSUES = 5000;

	/**
	 * Columns without which the checks cannot run meaningfully.
	 *
	 * @var string[]
	 */
	private $required_columns = array( 'name', 'sku' );

	/**
	 * Columns WooCommerce product CSVs normally contain.
	 *
	 * @var string[]
	 */
	private $recommended_columns = array( 'type', 'regular price' );

	/**
	 * Header aliases mapped to canonical WooCommerce column names.
	 *
	 * @var array<string,string>
	 */
	private $aliases = array(
		'product name'   => 'name',
		'title'          => 'name',
		'product sku'    => 'sku',
		'item sku'       => 'sku',
		'regular_price'  => 'regular price',
		'price'          => 'regular price',
		'sale_price'     => 'sale price',
		'stock quantity' => 'stock',
		'quantity'       => 'stock',
		'parent sku'     => 'parent',
		'parent id'      => 'parent',
		'product type'   => 'type',
	);

	/**
	 * Valid WooCommerce product types in a product CSV.
	 *
	 * @var string[]
	 */
	private $valid_types = array( 'simple', 'variable', 'variation', 'grouped', 'external' );

	/**
	 * Validate raw CSV file contents.
	 *
	 * @param string $contents Raw bytes of the uploaded file.
	 * @return array{
	 *     encoding: array{name:string,confidence:string,note:string},
	 *     delimiter: string,
	 *     columns: string[],
	 *     missing_required: string[],
	 *     missing_recommended: string[],
	 *     rows_checked: int,
	 *     truncated: bool,
	 *     preview_names: string[],
	 *     issues: array<int,array{severity:string,row:int,code:string,message:string,sku:string}>,
	 *     counts: array{error:int,warning:int}
	 * }
	 */
	public function validate( $contents ) {
		$issues = array();

		$encoding = $this->detect_encoding( $contents );
		$text     = $this->to_utf8( $contents, $encoding['name'] );

		if ( 'UTF-8' !== $encoding['name'] ) {
			$issues[] = $this->issue(
				'warning',
				0,
				'encoding_not_utf8',
				sprintf(
					'File appears to be encoded in %s, not UTF-8. WooCommerce expects UTF-8; importing as-is will likely garble non-English product names. Re-save/export the file as UTF-8 (CSV UTF-8 in Excel) before importing.',
					$encoding['name']
				),
				''
			);
		} elseif ( $this->looks_like_mojibake( $text ) ) {
			$issues[] = $this->issue(
				'warning',
				0,
				'possible_mojibake',
				'File is valid UTF-8 but contains character patterns that look like previously garbled text (mojibake). Check the preview names below before importing.',
				''
			);
		}

		$delimiter = $this->detect_delimiter( $text );
		$rows      = $this->parse_csv( $text, $delimiter );

		if ( empty( $rows ) ) {
			$issues[] = $this->issue( 'error', 0, 'empty_file', 'The file contains no rows.', '' );
			return $this->result( $encoding, $delimiter, array(), $this->required_columns, $this->recommended_columns, 0, false, array(), $issues, $text );
		}

		$headers = $this->normalize_headers( $rows[0] );
		$index   = array();
		foreach ( $headers as $position => $header ) {
			if ( '' !== $header && ! isset( $index[ $header ] ) ) {
				$index[ $header ] = $position;
			}
		}

		$missing_required    = array_values( array_diff( $this->required_columns, array_keys( $index ) ) );
		$missing_recommended = array_values( array_diff( $this->recommended_columns, array_keys( $index ) ) );

		foreach ( $missing_required as $column ) {
			$issues[] = $this->issue(
				'error',
				1,
				'missing_required_column',
				sprintf( 'Required column "%s" is missing. WooCommerce product CSVs need a Name and SKU column for a safe import.', $column ),
				''
			);
		}
		foreach ( $missing_recommended as $column ) {
			$issues[] = $this->issue(
				'warning',
				1,
				'missing_recommended_column',
				sprintf( 'Column "%s" is missing. Imports usually need it; check this is intentional.', $column ),
				''
			);
		}

		$data_rows = array_slice( $rows, 1 );
		$truncated = false;
		if ( count( $data_rows ) > self::MAX_ROWS ) {
			$data_rows = array_slice( $data_rows, 0, self::MAX_ROWS );
			$truncated = true;
			$issues[]  = $this->issue(
				'warning',
				0,
				'rows_truncated',
				sprintf( 'File has more than %d product rows; only the first %d were checked.', self::MAX_ROWS, self::MAX_ROWS ),
				''
			);
		}

		// First pass: collect SKUs so duplicates and variation parents can be checked.
		$sku_rows = array();
		foreach ( $data_rows as $offset => $row ) {
			$sku = $this->cell( $row, $index, 'sku' );
			if ( '' !== $sku ) {
				$sku_rows[ $sku ][] = $offset + 2; // CSV line number (header is line 1).
			}
		}
		foreach ( $sku_rows as $sku => $lines ) {
			if ( count( $lines ) > 1 ) {
				foreach ( array_slice( $lines, 1 ) as $line ) {
					$issues[] = $this->issue(
						'error',
						$line,
						'duplicate_sku',
						sprintf( 'SKU "%s" also appears on line %d. Duplicate SKUs cause imports to overwrite or fail.', $sku, $lines[0] ),
						$sku
					);
				}
			}
		}

		$preview_names = array();
		$rows_checked  = 0;

		foreach ( $data_rows as $offset => $row ) {
			$line = $offset + 2;
			if ( $this->is_blank_row( $row ) ) {
				continue;
			}
			++$rows_checked;

			$type   = strtolower( $this->cell( $row, $index, 'type' ) );
			$sku    = $this->cell( $row, $index, 'sku' );
			$name   = $this->cell( $row, $index, 'name' );
			$parent = $this->cell( $row, $index, 'parent' );

			if ( count( $preview_names ) < 5 && '' !== $name ) {
				$preview_names[] = $name;
			}

			if ( '' !== $type && ! in_array( $type, $this->valid_types, true ) ) {
				$issues[] = $this->issue(
					'error',
					$line,
					'invalid_type',
					sprintf( 'Type "%s" is not a WooCommerce product type (simple, variable, variation, grouped, external).', $type ),
					$sku
				);
			}

			if ( '' === $name ) {
				$issues[] = $this->issue(
					'variation' === $type ? 'warning' : 'error',
					$line,
					'empty_name',
					'Product name is empty.',
					$sku
				);
			}

			if ( isset( $index['sku'] ) && '' === $sku ) {
				$issues[] = $this->issue(
					'error',
					$line,
					'missing_sku',
					'SKU is empty. Without an SKU, re-imports create duplicate products instead of updating them.',
					''
				);
			}
			if ( '' !== $sku && preg_match( '/\s/', $sku ) ) {
				$issues[] = $this->issue(
					'warning',
					$line,
					'sku_whitespace',
					sprintf( 'SKU "%s" contains whitespace, which often breaks matching on re-import.', $sku ),
					$sku
				);
			}

			if ( 'variation' === $type ) {
				if ( '' === $parent ) {
					$issues[] = $this->issue(
						'error',
						$line,
						'variation_no_parent',
						'Variation row has no Parent value, so it cannot be attached to a variable product.',
						$sku
					);
				} elseif ( ctype_digit( $parent ) ) {
					$issues[] = $this->issue(
						'warning',
						$line,
						'variation_parent_id',
						sprintf( 'Variation parent "%s" looks like a numeric product ID. IDs only match on the store they came from; a parent SKU is safer for a new store.', $parent ),
						$sku
					);
				} elseif ( ! isset( $sku_rows[ $parent ] ) ) {
					$issues[] = $this->issue(
						'error',
						$line,
						'orphan_variation',
						sprintf( 'Variation parent SKU "%s" does not appear anywhere in this file. The variation would be orphaned or skipped.', $parent ),
						$sku
					);
				}
			}

			$regular = $this->cell( $row, $index, 'regular price' );
			$sale    = $this->cell( $row, $index, 'sale price' );
			$this->check_price( $issues, $line, $sku, 'Regular price', $regular, 'simple' === $type || 'external' === $type );
			$this->check_price( $issues, $line, $sku, 'Sale price', $sale, false );

			if ( '' !== $regular && '' !== $sale && is_numeric( $regular ) && is_numeric( $sale ) && (float) $sale > (float) $regular ) {
				$issues[] = $this->issue(
					'error',
					$line,
					'sale_above_regular',
					sprintf( 'Sale price (%s) is higher than regular price (%s).', $sale, $regular ),
					$sku
				);
			}
			if ( '' !== $sale && '' === $regular ) {
				$issues[] = $this->issue(
					'warning',
					$line,
					'sale_without_regular',
					'Sale price is set but regular price is empty.',
					$sku
				);
			}

			$stock = $this->cell( $row, $index, 'stock' );
			if ( '' !== $stock ) {
				if ( ! preg_match( '/^-?\d+$/', $stock ) ) {
					$issues[] = $this->issue(
						'error',
						$line,
						'invalid_stock',
						sprintf( 'Stock "%s" is not a whole number.', $stock ),
						$sku
					);
				} elseif ( (int) $stock < 0 ) {
					$issues[] = $this->issue(
						'error',
						$line,
						'negative_stock',
						sprintf( 'Stock is negative (%s).', $stock ),
						$sku
					);
				}
			}

			if ( count( $issues ) >= self::MAX_ISSUES ) {
				$issues[] = $this->issue(
					'warning',
					0,
					'issues_truncated',
					sprintf( 'More than %d issues found; the list was truncated. Fix the reported problems and check again.', self::MAX_ISSUES ),
					''
				);
				break;
			}
		}

		return $this->result( $encoding, $delimiter, $headers, $missing_required, $missing_recommended, $rows_checked, $truncated, $preview_names, $issues, $text );
	}

	/**
	 * Detect the likely text encoding of raw bytes.
	 *
	 * @param string $contents Raw bytes.
	 * @return array{name:string,confidence:string,note:string}
	 */
	public function detect_encoding( $contents ) {
		if ( 0 === strncmp( $contents, "\xEF\xBB\xBF", 3 ) ) {
			return array( 'name' => 'UTF-8', 'confidence' => 'high', 'note' => 'UTF-8 byte order mark found.' );
		}
		if ( 0 === strncmp( $contents, "\xFF\xFE", 2 ) ) {
			return array( 'name' => 'UTF-16LE', 'confidence' => 'high', 'note' => 'UTF-16LE byte order mark found.' );
		}
		if ( 0 === strncmp( $contents, "\xFE\xFF", 2 ) ) {
			return array( 'name' => 'UTF-16BE', 'confidence' => 'high', 'note' => 'UTF-16BE byte order mark found.' );
		}
		if ( mb_check_encoding( $contents, 'UTF-8' ) ) {
			return array( 'name' => 'UTF-8', 'confidence' => 'high', 'note' => 'Content is valid UTF-8.' );
		}

		// Not valid UTF-8: score legacy CJK encodings by how cleanly they decode.
		$candidates = array( 'BIG-5', 'GB18030', 'SJIS-win', 'EUC-JP', 'EUC-KR' );
		$best       = null;
		$best_score = null;
		$second     = null;
		foreach ( $candidates as $candidate ) {
			$score = $this->decode_score( $contents, $candidate );
			if ( null === $best_score || $score < $best_score ) {
				$second     = $best_score;
				$best_score = $score;
				$best       = $candidate;
			} elseif ( null === $second || $score < $second ) {
				$second = $score;
			}
		}

		$names = array(
			'BIG-5'    => 'Big5',
			'GB18030'  => 'GBK/GB2312 (GB18030)',
			'SJIS-win' => 'Shift-JIS',
			'EUC-JP'   => 'EUC-JP',
			'EUC-KR'   => 'EUC-KR',
		);
		$confidence = ( null !== $second && $second - $best_score < 5 ) ? 'low' : 'medium';

		return array(
			'name'       => isset( $names[ $best ] ) ? $names[ $best ] : $best,
			'confidence' => $confidence,
			'note'       => 'Not valid UTF-8; best-matching legacy encoding shown. Big5 and GBK byte ranges overlap, so treat this as a strong hint, not proof.',
		);
	}

	/**
	 * Score how cleanly bytes decode from a candidate encoding (lower is better).
	 *
	 * @param string $contents  Raw bytes.
	 * @param string $candidate Encoding name understood by mbstring.
	 * @return float
	 */
	private function decode_score( $contents, $candidate ) {
		$decoded = mb_convert_encoding( $contents, 'UTF-8', $candidate );
		if ( false === $decoded || '' === $decoded ) {
			return PHP_FLOAT_MAX;
		}
		$replacements = substr_count( $decoded, "\xEF\xBF\xBD" ); // U+FFFD.
		$controls     = preg_match_all( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $decoded );
		$private_use  = preg_match_all( '/[\x{E000}-\x{F8FF}]/u', $decoded );
		$score        = ( $replacements * 10 ) + ( $controls * 5 ) + ( $private_use * 3 );

		// Big5 and GBK byte ranges overlap heavily, so "decodes without
		// errors" is not enough: GBK bytes often decode as valid (but wrong)
		// Big5 characters. Use script/language signals to break the tie:
		// kana implies Japanese, hangul implies Korean, and characters that
		// exist only in Simplified or only in Traditional Chinese indicate
		// which Chinese encoding produced readable text.
		$kana   = preg_match_all( '/[\x{3040}-\x{30FF}]/u', $decoded );
		$hangul = preg_match_all( '/[\x{AC00}-\x{D7AF}]/u', $decoded );
		// Distinctive Simplified-only and Traditional-only common characters.
		$simplified  = preg_match_all( '/[简体产名称厂这国时为发过进远运还对开关系现点实应让给经结总样]/u', $decoded );
		$traditional = preg_match_all( '/[繁體產品名稱廠這國時為發過進遠運還對開關係現點實應讓給經結總樣]/u', $decoded );

		// Kana/hangul only count as evidence when they dominate the
		// non-ASCII text: Chinese bytes decoded as EUC-KR or Shift-JIS
		// also produce stray hangul/kana, but at low proportions.
		$non_ascii    = max( 1, preg_match_all( '/[^\x00-\x7F]/u', $decoded ) );
		$kana_ratio   = $kana / $non_ascii;
		$hangul_ratio = $hangul / $non_ascii;
		if ( 'SJIS-win' === $candidate || 'EUC-JP' === $candidate ) {
			$score -= ( $kana_ratio > 0.25 ) ? 12 : 0;
		} else {
			$score += $kana * 3;
		}
		if ( 'EUC-KR' === $candidate ) {
			$score -= ( $hangul_ratio > 0.5 ) ? 12 : 0;
		} else {
			$score += $hangul * 3;
		}
		if ( 'BIG-5' === $candidate ) {
			$score -= min( 30, $traditional * 3 );
			$score += $simplified * 2;
		}
		if ( 'GB18030' === $candidate ) {
			$score -= min( 30, $simplified * 3 );
			$score += $traditional * 2;
		}
		return $score;
	}

	/**
	 * Convert raw bytes to UTF-8 text using the detected encoding.
	 *
	 * @param string $contents Raw bytes.
	 * @param string $encoding Detected encoding label.
	 * @return string
	 */
	private function to_utf8( $contents, $encoding ) {
		$map = array(
			'Big5'             => 'BIG-5',
			'GBK/GB2312 (GB18030)' => 'GB18030',
			'Shift-JIS'        => 'SJIS-win',
		);
		$from = isset( $map[ $encoding ] ) ? $map[ $encoding ] : $encoding;
		if ( 'UTF-8' === $from ) {
			$text = $contents;
		} else {
			$text = mb_convert_encoding( $contents, 'UTF-8', $from );
			if ( false === $text ) {
				$text = $contents;
			}
		}
		// Strip a UTF-8 BOM so the first header is clean.
		if ( 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ) {
			$text = substr( $text, 3 );
		}
		return $text;
	}

	/**
	 * Heuristic: valid UTF-8 that still looks like double-encoded mojibake.
	 *
	 * @param string $text UTF-8 text.
	 * @return bool
	 */
	private function looks_like_mojibake( $text ) {
		$sample = substr( $text, 0, 200000 );
		$hits   = preg_match_all( '/(Ã.|Â.|â€|æ—|çš|è¿|ï¼)/u', $sample );
		return $hits >= 5;
	}

	/**
	 * Guess the CSV delimiter from the header line.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	private function detect_delimiter( $text ) {
		$first_line = strtok( $text, "\r\n" );
		if ( false === $first_line ) {
			return ',';
		}
		$best       = ',';
		$best_count = -1;
		foreach ( array( ',', ';', "\t", '|' ) as $candidate ) {
			$count = substr_count( $first_line, $candidate );
			if ( $count > $best_count ) {
				$best_count = $count;
				$best       = $candidate;
			}
		}
		return $best;
	}

	/**
	 * Parse CSV text into rows of strings.
	 *
	 * @param string $text      UTF-8 text.
	 * @param string $delimiter Delimiter character.
	 * @return array<int,array<int,string>>
	 */
	private function parse_csv( $text, $delimiter ) {
		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream, no file written.
		if ( false === $handle ) {
			return array();
		}
		fwrite( $handle, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.
		rewind( $handle );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) ) {
			$rows[] = array_map(
				static function ( $value ) {
					return null === $value ? '' : $value;
				},
				$row
			);
			if ( count( $rows ) > self::MAX_ROWS + 1 ) {
				break;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		return $rows;
	}

	/**
	 * Normalize header names and apply aliases.
	 *
	 * @param array<int,string> $header_row Raw header cells.
	 * @return string[]
	 */
	private function normalize_headers( $header_row ) {
		$headers = array();
		foreach ( $header_row as $cell ) {
			$header = strtolower( trim( $cell ) );
			$header = preg_replace( '/\s+/', ' ', $header );
			if ( isset( $this->aliases[ $header ] ) ) {
				$header = $this->aliases[ $header ];
			}
			$headers[] = $header;
		}
		return $headers;
	}

	/**
	 * Get a trimmed cell value by canonical column name.
	 *
	 * @param array<int,string>   $row   Row cells.
	 * @param array<string,int>   $index Column name to position.
	 * @param string              $name  Canonical column name.
	 * @return string
	 */
	private function cell( $row, $index, $name ) {
		if ( ! isset( $index[ $name ] ) || ! isset( $row[ $index[ $name ] ] ) ) {
			return '';
		}
		return trim( $row[ $index[ $name ] ] );
	}

	/**
	 * Whether a row is entirely blank.
	 *
	 * @param array<int,string> $row Row cells.
	 * @return bool
	 */
	private function is_blank_row( $row ) {
		foreach ( $row as $cell ) {
			if ( '' !== trim( $cell ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate one price cell, appending issues by reference.
	 *
	 * @param array  $issues   Issue list (by reference).
	 * @param int    $line     CSV line number.
	 * @param string $sku      Row SKU for context.
	 * @param string $label    Human-readable price label.
	 * @param string $value    Raw price value.
	 * @param bool   $expected Whether an empty price is worth a warning.
	 * @return void
	 */
	private function check_price( &$issues, $line, $sku, $label, $value, $expected ) {
		if ( '' === $value ) {
			if ( $expected ) {
				$issues[] = $this->issue(
					'warning',
					$line,
					'empty_price',
					sprintf( '%s is empty. The product will import with no price.', $label ),
					$sku
				);
			}
			return;
		}
		// Tolerate a leading currency symbol for the numeric test, but flag it.
		$numeric = preg_replace( '/^[\$€£¥]/u', '', $value );
		if ( $numeric !== $value ) {
			$issues[] = $this->issue(
				'warning',
				$line,
				'price_currency_symbol',
				sprintf( '%s "%s" contains a currency symbol. WooCommerce expects a plain number.', $label, $value ),
				$sku
			);
		}
		if ( ! is_numeric( $numeric ) ) {
			$issues[] = $this->issue(
				'error',
				$line,
				'invalid_price',
				sprintf( '%s "%s" is not a number.', $label, $value ),
				$sku
			);
		} elseif ( (float) $numeric < 0 ) {
			$issues[] = $this->issue(
				'error',
				$line,
				'negative_price',
				sprintf( '%s is negative (%s).', $label, $value ),
				$sku
			);
		}
	}

	/**
	 * Build one issue record.
	 *
	 * @param string $severity 'error' or 'warning'.
	 * @param int    $row      CSV line number, 0 for file-level issues.
	 * @param string $code     Machine-readable code.
	 * @param string $message  Plain-language explanation.
	 * @param string $sku      Related SKU, if any.
	 * @return array{severity:string,row:int,code:string,message:string,sku:string}
	 */
	private function issue( $severity, $row, $code, $message, $sku ) {
		return array(
			'severity' => $severity,
			'row'      => $row,
			'code'     => $code,
			'message'  => $message,
			'sku'      => $sku,
		);
	}

	/**
	 * Assemble the final result array with severity counts.
	 *
	 * @param array    $encoding            Encoding info.
	 * @param string   $delimiter           Detected delimiter.
	 * @param string[] $columns             Normalized columns.
	 * @param string[] $missing_required    Missing required columns.
	 * @param string[] $missing_recommended Missing recommended columns.
	 * @param int      $rows_checked        Non-blank data rows checked.
	 * @param bool     $truncated           Whether row checking was truncated.
	 * @param string[] $preview_names       First product names as decoded.
	 * @param array    $issues              Issue list.
	 * @return array
	 */
	private function result( $encoding, $delimiter, $columns, $missing_required, $missing_recommended, $rows_checked, $truncated, $preview_names, $issues, $utf8_text ) {
		$counts = array(
			'error'   => 0,
			'warning' => 0,
		);
		foreach ( $issues as $issue ) {
			if ( isset( $counts[ $issue['severity'] ] ) ) {
				++$counts[ $issue['severity'] ];
			}
		}
		return array(
			'encoding'            => $encoding,
			'delimiter'           => $delimiter,
			'columns'             => $columns,
			'missing_required'    => $missing_required,
			'missing_recommended' => $missing_recommended,
			'rows_checked'        => $rows_checked,
			'truncated'           => $truncated,
			'preview_names'       => $preview_names,
			'issues'              => $issues,
			'counts'              => $counts,
			// Encoding-repaired export: same columns/data, transcoded to
			// UTF-8 with BOM so Excel and WooCommerce read it correctly.
			// This fixes encoding only; it does not fix duplicate SKUs,
			// orphan variations, or price/stock errors in the report.
			'cleaned_csv'         => "\xEF\xBB\xBF" . $utf8_text,
		);
	}
}
