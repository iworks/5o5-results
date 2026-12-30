#!/usr/bin/php
<?php

$repository_root = dirname( __DIR__ );
$events_file     = $repository_root . '/data/events-list.csv';
$results_root    = $repository_root . '/data/results';

if ( ! is_file( $events_file ) || ! is_dir( $results_root ) ) {
	fwrite( STDERR, "Could not find data/events-list.csv or data/results/.\n" );
	exit( 1 );
}

$handle = fopen( $events_file, 'r' );
if ( false === $handle ) {
	fwrite( STDERR, "Could not read data/events-list.csv.\n" );
	exit( 1 );
}

$header = fgetcsv( $handle );
if ( false === $header ) {
	fwrite( STDERR, "data/events-list.csv is empty.\n" );
	fclose( $handle );
	exit( 1 );
}

$file_column = array_search( 'File', $header, true );
if ( false === $file_column ) {
	fwrite( STDERR, "Could not find the File column in data/events-list.csv.\n" );
	fclose( $handle );
	exit( 1 );
}

$references = array();
$line       = 1;
while ( ( $row = fgetcsv( $handle ) ) !== false ) {
	$line++;
	$path = isset( $row[ $file_column ] ) ? trim( $row[ $file_column ] ) : '';
	if ( '' === $path ) {
		continue;
	}
	$references[ $path ][] = $line;
}
fclose( $handle );

$result_files = array();
$iterator     = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $results_root, FilesystemIterator::SKIP_DOTS )
);
foreach ( $iterator as $file ) {
	if ( ! $file->isFile() || 'csv' !== strtolower( $file->getExtension() ) ) {
		continue;
	}
	$path = str_replace(
		DIRECTORY_SEPARATOR,
		'/',
		substr( $file->getPathname(), strlen( $results_root ) + 1 )
	);
	if ( '_blank.csv' === $path ) {
		continue;
	}
	$result_files[] = $path;
}
sort( $result_files );

$result_file_lookup = array_fill_keys( $result_files, true );
$missing            = array();
$duplicates         = array();
foreach ( $references as $path => $lines ) {
	if ( ! isset( $result_file_lookup[ $path ] ) ) {
		$missing[] = $path;
	}
	if ( 1 < count( $lines ) ) {
		$duplicates[ $path ] = $lines;
	}
}

$unreferenced = array_values( array_diff( $result_files, array_keys( $references ) ) );
$bad_names    = array();
$bad_years    = array();
$bad_layouts  = array();

foreach ( $result_files as $path ) {
	$parts    = explode( '/', $path );
	$filename = end( $parts );
	$parent   = $parts[0];
	$matches  = array();
	$year     = array();
	$category = isset( $parts[1] ) ? $parts[1] : '';

	if ( ! preg_match( '/^([0-9]{4})(?:-[0-9]{2}-[0-9]{2})?\.[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)*(?:\.[A-Z]{3})?\.csv$/', $filename, $matches ) ) {
		$bad_names[] = $path;
	}
	if ( preg_match( '/^([0-9]{4})/', $filename, $year ) && $year[1] !== $parent ) {
		$bad_years[] = $path;
	}

	if (
		( 'world' === $category || 'continental' === $category ) && 3 !== count( $parts )
		|| 'country' === $category && 4 !== count( $parts )
		|| ! in_array( $category, array( 'world', 'continental', 'country' ), true )
	) {
		$bad_layouts[] = $path;
	}
}

printf(
	"Checked %d result CSV files and %d event-list references.\n",
	count( $result_files ),
	array_sum( array_map( 'count', $references ) )
);

foreach ( $missing as $path ) {
	echo "ERROR: event-list path does not exist: {$path}\n";
}
foreach ( $duplicates as $path => $lines ) {
	printf( "WARNING: path is referenced on CSV lines %s: %s\n", implode( ', ', $lines ), $path );
}
foreach ( $unreferenced as $path ) {
	echo "WARNING: result file is not referenced by events-list.csv: {$path}\n";
}
foreach ( $bad_names as $path ) {
	echo "WARNING: filename does not match the recommended convention: {$path}\n";
}
foreach ( $bad_years as $path ) {
	echo "WARNING: filename year does not match its results folder: {$path}\n";
}
foreach ( $bad_layouts as $path ) {
	echo "WARNING: result file is outside the expected category folder layout: {$path}\n";
}

printf(
	"Summary: %d missing references, %d duplicate paths, %d unreferenced files, %d naming warnings, %d year warnings, %d layout warnings.\n",
	count( $missing ),
	count( $duplicates ),
	count( $unreferenced ),
	count( $bad_names ),
	count( $bad_years ),
	count( $bad_layouts )
);

exit( empty( $missing ) ? 0 : 1 );
