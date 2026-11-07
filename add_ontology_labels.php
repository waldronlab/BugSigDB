<?php
/**
 * Add an "Ontology label" column to an experiments CSV.
 *
 * The label is the current OLS label for each ID in "EFO ID".
 * Condition stays the BugSigDB glossary title.
 *
 * Usage: php add_ontology_labels.php <experiments.csv>
 *
 * A missing OLS term leaves that label empty. A failed request does too.
 * The script still rewrites the file and exits 0 so the export can upload.
 */

/**
 * @return list<string>
 */
function extractOboIds( string $cell ): array {
	if ( !preg_match_all( '/[A-Za-z][A-Za-z0-9_]*:[A-Za-z0-9]+/', $cell, $matches ) ) {
		return [];
	}
	return $matches[0];
}

/**
 * BugSigDB stores Orphanet links as ORPHANET:N. OLS calls that ontology ORDO.
 *
 * @return list<string>
 */
function alternateOboIds( string $id ): array {
	$ids = [ $id ];
	if ( preg_match( '/^ORPHANET:(.+)$/i', $id, $matches ) ) {
		$ids[] = 'ORDO:' . $matches[1];
	}
	return $ids;
}

function normLabel( string $value ): string {
	return mb_strtolower( trim( str_replace( '_', ' ', $value ) ), 'UTF-8' );
}

function oboPrefix( string $oboId ): string {
	$pos = strpos( $oboId, ':' );
	if ( $pos === false ) {
		return '';
	}
	return strtolower( substr( $oboId, 0, $pos ) );
}

/**
 * Prefer the defining ontology whose name matches the ID prefix.
 * If nothing is defining and every copy has the same label, use that label.
 *
 * @param list<array<string,mixed>> $terms
 * @return array<string,mixed>|null
 */
function pickCurrentTerm( array $terms ): ?array {
	if ( $terms === [] ) {
		return null;
	}
	$defining = [];
	foreach ( $terms as $term ) {
		if ( !empty( $term['is_defining_ontology'] ) ) {
			$defining[] = $term;
		}
	}
	foreach ( $defining as $term ) {
		$prefix = oboPrefix( (string)( $term['obo_id'] ?? '' ) );
		$onto = strtolower( (string)( $term['ontology_name'] ?? '' ) );
		if ( $prefix !== '' && $onto === $prefix ) {
			return $term;
		}
	}
	if ( $defining !== [] ) {
		return $defining[0];
	}
	$labels = [];
	foreach ( $terms as $term ) {
		$label = normLabel( (string)( $term['label'] ?? '' ) );
		if ( $label !== '' ) {
			$labels[$label] = true;
		}
	}
	if ( count( $labels ) === 1 ) {
		return $terms[0];
	}
	return null;
}

/**
 * @param array<string,?string> $labelsById Stored ID => label, null if unknown
 */
function labelsForCell( string $cell, array $labelsById ): string {
	$ids = extractOboIds( $cell );
	if ( $ids === [] ) {
		return '';
	}
	$labels = [];
	foreach ( $ids as $id ) {
		$labels[] = $labelsById[$id] ?? '';
	}
	return implode( ',', $labels );
}

/**
 * @param list<array<string,mixed>>|null $terms null when the request failed
 */
function labelFromTerms( ?array $terms ): ?string {
	if ( $terms === null || $terms === [] ) {
		return null;
	}
	$term = pickCurrentTerm( $terms );
	if ( $term === null ) {
		return null;
	}
	$label = trim( (string)( $term['label'] ?? '' ) );
	return $label === '' ? null : $label;
}

/**
 * @param resource $handle
 * @return list<string>|null
 */
function readExperimentsCsvRow( $handle ): ?array {
	$row = fgetcsv( $handle );
	if ( $row === false || $row === null || $row === [ null ] ) {
		return null;
	}
	return $row;
}

function olsTermsUrl( string $oboId ): string {
	return 'https://www.ebi.ac.uk/ols4/api/terms?obo_id=' . rawurlencode( $oboId );
}

function olsSearchUrl( string $oboId ): string {
	return 'https://www.ebi.ac.uk/ols4/api/search?q=' . rawurlencode( $oboId )
		. '&exact=true&queryFields=obo_id&rows=1';
}

/**
 * @param array<string,string> $urls id or url => url
 * @return array<string,?array<string,mixed>>
 */
function fetchJsonMany( array $urls ): array {
	if ( $urls === [] ) {
		return [];
	}
	$multi = curl_multi_init();
	$handles = [];
	foreach ( $urls as $key => $url ) {
		$ch = curl_init( $url );
		curl_setopt_array( $ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_USERAGENT => 'BugSigDB-export',
			CURLOPT_HTTPHEADER => [ 'Accept: application/json' ],
		] );
		curl_multi_add_handle( $multi, $ch );
		$handles[$key] = $ch;
	}
	do {
		$status = curl_multi_exec( $multi, $active );
		if ( $active ) {
			curl_multi_select( $multi );
		}
	} while ( $active && $status === CURLM_OK );

	$out = [];
	foreach ( $handles as $key => $ch ) {
		$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$body = curl_multi_getcontent( $ch );
		$decoded = null;
		if ( is_string( $body ) && $code >= 200 && $code < 300 ) {
			$parsed = json_decode( $body, true );
			if ( is_array( $parsed ) ) {
				$decoded = $parsed;
			}
		}
		$out[$key] = $decoded;
		curl_multi_remove_handle( $multi, $ch );
		curl_close( $ch );
	}
	curl_multi_close( $multi );
	return $out;
}

/**
 * @param array<string,mixed>|null $payload
 * @return list<array<string,mixed>>|null
 */
function termsFromPayload( ?array $payload ): ?array {
	if ( $payload === null ) {
		return null;
	}
	$terms = $payload['_embedded']['terms'] ?? null;
	return is_array( $terms ) ? array_values( $terms ) : [];
}

/**
 * @param list<string> $ids
 * @return array{labels:array<string,?string>,errors:int,missing:int}
 */
function lookupOntologyLabels( array $ids ): array {
	$labels = [];
	$errors = 0;
	$missing = 0;
	foreach ( array_chunk( $ids, 8 ) as $chunk ) {
		$urls = [];
		foreach ( $chunk as $id ) {
			foreach ( alternateOboIds( $id ) as $candidate ) {
				$urls[$candidate] = olsTermsUrl( $candidate );
			}
		}
		$payloads = fetchJsonMany( $urls );
		$retry = [];
		foreach ( $chunk as $id ) {
			$resolved = resolveFromPayloads( $id, $payloads );
			if ( $resolved['retry'] ) {
				$retry[] = $id;
				continue;
			}
			$labels[$id] = $resolved['label'];
			if ( $resolved['error'] ) {
				$errors++;
			} elseif ( $resolved['label'] === null ) {
				$missing++;
			}
		}
		if ( $retry === [] ) {
			continue;
		}
		$searchUrls = [];
		foreach ( $retry as $id ) {
			$searchUrls[$id] = olsSearchUrl( $id );
		}
		$searches = fetchJsonMany( $searchUrls );
		$canonicalUrls = [];
		$canonicalById = [];
		foreach ( $retry as $id ) {
			$canonical = canonicalOboId( $searches[$id] ?? null );
			$canonicalById[$id] = $canonical;
			if ( is_string( $canonical ) && $canonical !== '' ) {
				$canonicalUrls[$canonical] = olsTermsUrl( $canonical );
			}
		}
		$canonicalPayloads = fetchJsonMany( $canonicalUrls );
		foreach ( $retry as $id ) {
			$canonical = $canonicalById[$id];
			if ( !is_string( $canonical ) || $canonical === '' ) {
				$labels[$id] = null;
				if ( ( $searches[$id] ?? null ) === null ) {
					$errors++;
				} else {
					$missing++;
				}
				continue;
			}
			$terms = termsFromPayload( $canonicalPayloads[$canonical] ?? null );
			if ( $terms === null ) {
				$labels[$id] = null;
				$errors++;
				continue;
			}
			$label = labelFromTerms( $terms );
			$labels[$id] = $label;
			if ( $label === null ) {
				$missing++;
			}
		}
	}
	return [ 'labels' => $labels, 'errors' => $errors, 'missing' => $missing ];
}

/**
 * @param array<string,?array<string,mixed>> $payloads
 * @return array{label:?string,error:bool,retry:bool}
 */
function resolveFromPayloads( string $id, array $payloads ): array {
	$error = false;
	foreach ( alternateOboIds( $id ) as $candidate ) {
		if ( !array_key_exists( $candidate, $payloads ) ) {
			$error = true;
			continue;
		}
		$terms = termsFromPayload( $payloads[$candidate] );
		if ( $terms === null ) {
			$error = true;
			continue;
		}
		if ( $terms !== [] ) {
			return [ 'label' => labelFromTerms( $terms ), 'error' => false, 'retry' => false ];
		}
	}
	return [ 'label' => null, 'error' => $error, 'retry' => !$error ];
}

/**
 * @param array<string,mixed>|null $payload
 */
function canonicalOboId( ?array $payload ): ?string {
	if ( $payload === null ) {
		return null;
	}
	$docs = $payload['response']['docs'] ?? [];
	if ( !is_array( $docs ) || $docs === [] ) {
		return null;
	}
	$oboId = $docs[0]['obo_id'] ?? null;
	return is_string( $oboId ) && $oboId !== '' ? $oboId : null;
}

/**
 * @param list<string> $header
 * @param list<string> $row
 * @return list<string>
 */
function rowWithOntologyLabel( array $header, array $row, int $efoIdx, ?int $labelIdx, string $label ): array {
	if ( count( $row ) < count( $header ) ) {
		$row = array_pad( $row, count( $header ), '' );
	}
	if ( $labelIdx === null ) {
		array_splice( $row, $efoIdx + 1, 0, [ $label ] );
		return $row;
	}
	$row[$labelIdx] = $label;
	return $row;
}

/**
 * @param array<string,?string>|null $labelsById
 * @return array{filled:int,missing:int,errors:int}
 */
function addOntologyLabelColumn( string $path, ?array $labelsById = null ): array {
	$in = fopen( $path, 'r' );
	if ( $in === false ) {
		fwrite( STDERR, "Cannot read $path\n" );
		exit( 1 );
	}
	$header = readExperimentsCsvRow( $in );
	if ( $header === null ) {
		fwrite( STDERR, "Experiments CSV has no header\n" );
		fclose( $in );
		exit( 1 );
	}
	$efoIdx = array_search( 'EFO ID', $header, true );
	if ( $efoIdx === false ) {
		fwrite( STDERR, "Experiments CSV must have an EFO ID column\n" );
		fclose( $in );
		exit( 1 );
	}
	$labelIdx = array_search( 'Ontology label', $header, true );
	$insert = $labelIdx === false;
	if ( $insert ) {
		$labelIdx = null;
	}

	$rows = [];
	$ids = [];
	while ( ( $row = readExperimentsCsvRow( $in ) ) !== null ) {
		$rows[] = $row;
		$cell = $row[$efoIdx] ?? '';
		foreach ( extractOboIds( $cell ) as $id ) {
			$ids[$id] = true;
		}
	}
	fclose( $in );

	$stats = [ 'filled' => 0, 'missing' => 0, 'errors' => 0 ];
	if ( $labelsById === null ) {
		$lookedUp = lookupOntologyLabels( array_keys( $ids ) );
		$labelsById = $lookedUp['labels'];
		$stats['missing'] = $lookedUp['missing'];
		$stats['errors'] = $lookedUp['errors'];
	}

	$outPath = $path . '.tmp';
	$out = fopen( $outPath, 'w' );
	if ( $out === false ) {
		fwrite( STDERR, "Cannot write $outPath\n" );
		exit( 1 );
	}
	$outHeader = $header;
	if ( $insert ) {
		array_splice( $outHeader, $efoIdx + 1, 0, [ 'Ontology label' ] );
	}
	fputcsv( $out, $outHeader );
	foreach ( $rows as $row ) {
		$label = labelsForCell( (string)( $row[$efoIdx] ?? '' ), $labelsById );
		if ( $label !== '' ) {
			$stats['filled']++;
		}
		fputcsv( $out, rowWithOntologyLabel( $header, $row, $efoIdx, $insert ? null : $labelIdx, $label ) );
	}
	fclose( $out );
	if ( !rename( $outPath, $path ) ) {
		fwrite( STDERR, "Cannot replace $path\n" );
		exit( 1 );
	}
	return $stats;
}

if ( PHP_SAPI === 'cli' && isset( $argv[0] ) && realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	if ( $argc !== 2 ) {
		fwrite( STDERR, "Usage: php add_ontology_labels.php <experiments.csv>\n" );
		exit( 1 );
	}
	$stats = addOntologyLabelColumn( $argv[1] );
	fwrite( STDERR, sprintf(
		"Ontology labels: %d rows filled, %d ids not in OLS, %d id lookups failed\n",
		$stats['filled'],
		$stats['missing'],
		$stats['errors']
	) );
	exit( 0 );
}
