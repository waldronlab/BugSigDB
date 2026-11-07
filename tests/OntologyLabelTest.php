<?php
/**
 * Run: php tests/OntologyLabelTest.php
 */
require_once __DIR__ . '/../add_ontology_labels.php';

$failures = 0;

function expect( $label, $actual, $expected ) {
	global $failures;
	if ( $actual !== $expected ) {
		fwrite( STDERR, "FAIL $label: expected " . var_export( $expected, true )
			. ', got ' . var_export( $actual, true ) . "\n" );
		$failures++;
	}
}

expect( 'one id', extractOboIds( 'MONDO:0005575' ), [ 'MONDO:0005575' ] );
expect(
	'two ids',
	extractOboIds( 'MONDO:0024647,MONDO:0008171' ),
	[ 'MONDO:0024647', 'MONDO:0008171' ]
);
expect(
	'comma inside a single label is not an id split',
	extractOboIds( 'MONDO:0005416' ),
	[ 'MONDO:0005416' ]
);
expect( 'orphanet alias', alternateOboIds( 'ORPHANET:101953' ), [ 'ORPHANET:101953', 'ORDO:101953' ] );
expect( 'mondo has no alias', alternateOboIds( 'MONDO:0005180' ), [ 'MONDO:0005180' ] );

$mondoTerms = [
	[
		'ontology_name' => 'coho',
		'label' => 'Parkinson disease',
		'is_defining_ontology' => false,
		'obo_id' => 'MONDO:0005180',
	],
	[
		'ontology_name' => 'mondo',
		'label' => 'Parkinson disease',
		'is_defining_ontology' => true,
		'obo_id' => 'MONDO:0005180',
	],
];
expect( 'defining ontology', pickCurrentTerm( $mondoTerms )['ontology_name'], 'mondo' );

$labels = [
	'MONDO:0024647' => 'urolithiasis',
	'MONDO:0008171' => 'nephrolithiasis',
	'MONDO:0005416' => null,
];
expect(
	'labels stay aligned with ids',
	labelsForCell( 'MONDO:0024647,MONDO:0008171', $labels ),
	'urolithiasis,nephrolithiasis'
);
expect( 'missing id leaves an empty slot', labelsForCell( 'MONDO:0005416,MONDO:0008171', $labels ), ',nephrolithiasis' );
expect( 'no id', labelsForCell( '', $labels ), '' );

$dir = sys_get_temp_dir() . '/ontology-label-' . getmypid();
mkdir( $dir );
$path = $dir . '/experiments.csv';
file_put_contents( $path, implode( "\n", [
	'Condition,"EFO ID",State',
	'"Osteoarthritis, knee",MONDO:0005416,Complete',
	'Urolithiasis,MONDO:0024647,Complete',
] ) . "\n" );
addOntologyLabelColumn( $path, [
	'MONDO:0005416' => 'osteoarthritis, knee',
	'MONDO:0024647' => 'urolithiasis',
] );
$out = array_map( 'str_getcsv', file( $path, FILE_IGNORE_NEW_LINES ) );
expect( 'header', $out[0], [ 'Condition', 'EFO ID', 'Ontology label', 'State' ] );
expect( 'comma in the ontology label stays one field', $out[1][2], 'osteoarthritis, knee' );
expect( 'state stays in place', $out[1][3], 'Complete' );
expect( 'second row label', $out[2][2], 'urolithiasis' );

if ( $failures ) {
	fwrite( STDERR, "$failures failed\n" );
	exit( 1 );
}
echo "ok\n";
