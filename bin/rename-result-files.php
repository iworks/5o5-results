#!/usr/bin/php
<?php

function rename_result_files_fail( $message ) {
	fwrite( STDERR, $message . PHP_EOL );
	exit( 1 );
}

function rename_result_files_git( $repository_root, $arguments, &$output = null ) {
	$command = 'git -C ' . escapeshellarg( $repository_root );
	foreach ( $arguments as $argument ) {
		$command .= ' ' . escapeshellarg( $argument );
	}
	exec( $command . ' 2>&1', $output, $status );
	return $status;
}

function rename_result_files_path_is_safe( $path ) {
	if ( '' === $path || false !== strpos( $path, '\\' ) || '/' === $path[0] ) {
		return false;
	}
	foreach ( explode( '/', $path ) as $part ) {
		if ( '' === $part || '.' === $part || '..' === $part ) {
			return false;
		}
	}
	return true;
}

function rename_result_files_read_csv( $path ) {
	$handle = fopen( $path, 'r' );
	if ( false === $handle ) {
		rename_result_files_fail( "Could not read {$path}." );
	}
	$rows = array();
	while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
		$rows[] = $row;
	}
	fclose( $handle );
	return $rows;
}

function rename_result_files_rollback( $repository_root, $moved ) {
	$failed = false;
	foreach ( array_reverse( $moved ) as $move ) {
		$output = array();
		if (
			0 !== rename_result_files_git(
				$repository_root,
				array( 'mv', '--', $move['destination'], $move['source'] ),
				$output
			)
		) {
			fwrite(
				STDERR,
				"Could not roll back {$move['destination']} to {$move['source']}: "
				. implode( PHP_EOL, $output ) . PHP_EOL
			);
			$failed = true;
		}
	}
	return ! $failed;
}

$arguments = $argv;
array_shift( $arguments );
$apply = false;
if ( isset( $arguments[0] ) && '--apply' === $arguments[0] ) {
	$apply = true;
	array_shift( $arguments );
} elseif ( isset( $arguments[0] ) && '--dry-run' === $arguments[0] ) {
	array_shift( $arguments );
}
if ( 1 !== count( $arguments ) ) {
	fwrite(
		STDERR,
		"Usage: php bin/rename-result-files.php [--dry-run|--apply] mapping.csv\n"
		. "Mapping CSV columns: old_path,new_path (paths relative to data/results/).\n"
	);
	exit( 1 );
}

$repository_root = dirname( __DIR__ );
$events_file     = $repository_root . '/data/events-list.csv';
$results_root    = $repository_root . '/data/results';
$mapping_file    = $arguments[0];
$real_results_root = realpath( $results_root );

if ( ! is_file( $events_file ) || ! is_dir( $results_root ) || false === $real_results_root ) {
	rename_result_files_fail( 'Could not find data/events-list.csv or data/results/.' );
}
if ( ! is_file( $mapping_file ) || ! is_readable( $mapping_file ) ) {
	rename_result_files_fail( "Could not read mapping file: {$mapping_file}" );
}

$root_output = array();
if ( 0 !== rename_result_files_git( $repository_root, array( 'rev-parse', '--show-toplevel' ), $root_output ) ) {
	rename_result_files_fail( "This tool must run inside a Git working tree.\n" . implode( PHP_EOL, $root_output ) );
}
$git_root = realpath( trim( implode( PHP_EOL, $root_output ) ) );
if ( false === $git_root || $git_root !== realpath( $repository_root ) ) {
	rename_result_files_fail( 'Could not identify the repository root.' );
}

$mapping_rows = rename_result_files_read_csv( $mapping_file );
if ( empty( $mapping_rows ) ) {
	rename_result_files_fail( 'The mapping CSV is empty.' );
}
$mapping_header = $mapping_rows[0];
if ( isset( $mapping_header[0] ) ) {
	$mapping_header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $mapping_header[0] );
}
$old_column = array_search( 'old_path', $mapping_header, true );
$new_column = array_search( 'new_path', $mapping_header, true );
if ( false === $old_column || false === $new_column ) {
	rename_result_files_fail( 'The mapping CSV must have old_path and new_path columns.' );
}

$mappings = array();
$sources  = array();
$targets  = array();
foreach ( array_slice( $mapping_rows, 1 ) as $index => $row ) {
	$line        = $index + 2;
	$source      = isset( $row[ $old_column ] ) ? trim( $row[ $old_column ] ) : '';
	$destination = isset( $row[ $new_column ] ) ? trim( $row[ $new_column ] ) : '';
	if ( '' === $source && '' === $destination ) {
		continue;
	}
	if ( '' === $source || '' === $destination ) {
		rename_result_files_fail( "Mapping CSV line {$line} must have both old_path and new_path." );
	}
	if ( ! rename_result_files_path_is_safe( $source ) || ! rename_result_files_path_is_safe( $destination ) ) {
		rename_result_files_fail( "Mapping CSV line {$line} contains an unsafe path." );
	}
	if ( $source === $destination ) {
		rename_result_files_fail( "Mapping CSV line {$line} has identical old_path and new_path values." );
	}
	if ( dirname( $source ) !== dirname( $destination ) ) {
		rename_result_files_fail( "Mapping CSV line {$line} changes the folder; this tool only renames filenames." );
	}
	if ( isset( $sources[ $source ] ) || isset( $targets[ $destination ] ) ) {
		rename_result_files_fail( "Mapping CSV line {$line} repeats a source or destination path." );
	}

	$filename = basename( $destination );
	$parts    = explode( '/', $destination );
	$year     = array();
	if (
		! preg_match( '/^([0-9]{4})(?:-[0-9]{2}-[0-9]{2})?\.[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)*(?:\.[A-Z]{3})?\.csv$/', $filename, $matches )
		|| ! preg_match( '/^([0-9]{4})/', $filename, $year )
		|| $year[1] !== $parts[0]
	) {
		rename_result_files_fail( "Mapping CSV line {$line} destination does not match the recommended filename convention." );
	}

	$source_file      = $results_root . '/' . $source;
	$destination_file = $results_root . '/' . $destination;
	$source_directory = realpath( dirname( $source_file ) );
	if (
		false === $source_directory
		|| 0 !== strpos( $source_directory, $real_results_root . DIRECTORY_SEPARATOR )
		|| ! is_file( $source_file )
		|| is_link( $source_file )
	) {
		rename_result_files_fail( "Source is not a regular file: data/results/{$source}" );
	}
	if ( 'csv' !== strtolower( pathinfo( $source_file, PATHINFO_EXTENSION ) ) ) {
		rename_result_files_fail( "Source is not a CSV file: data/results/{$source}" );
	}
	if ( file_exists( $destination_file ) || is_link( $destination_file ) ) {
		rename_result_files_fail( "Destination already exists: data/results/{$destination}" );
	}
	$sources[ $source ]  = true;
	$targets[ $destination ] = true;
	$mappings[] = array(
		'source'      => 'data/results/' . $source,
		'destination' => 'data/results/' . $destination,
	);
}
if ( empty( $mappings ) ) {
	rename_result_files_fail( 'The mapping CSV contains no rename pairs.' );
}

$events_rows = rename_result_files_read_csv( $events_file );
if ( empty( $events_rows ) ) {
	rename_result_files_fail( 'data/events-list.csv is empty.' );
}
$events_header = $events_rows[0];
$has_bom       = isset( $events_header[0] ) && 1 === preg_match( '/^\xEF\xBB\xBF/', $events_header[0] );
if ( $has_bom ) {
	$events_header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $events_header[0] );
}
$file_column = array_search( 'File', $events_header, true );
if ( false === $file_column ) {
	rename_result_files_fail( 'Could not find the File column in data/events-list.csv.' );
}

$reference_counts = array_fill_keys( array_keys( $sources ), 0 );
foreach ( array_slice( $events_rows, 1 ) as $row ) {
	$path = isset( $row[ $file_column ] ) ? trim( $row[ $file_column ] ) : '';
	if ( isset( $reference_counts[ $path ] ) ) {
		$reference_counts[ $path ]++;
	}
}

foreach ( $mappings as $mapping ) {
	$tracked_output  = array();
	if (
		0 !== rename_result_files_git(
			$repository_root,
			array( 'ls-files', '--error-unmatch', $mapping['source'] ),
			$tracked_output
		)
	) {
		rename_result_files_fail( "Source is not tracked by Git: {$mapping['source']}" );
	}
}

if ( $apply ) {
	$check_paths = array( 'data/events-list.csv' );
	foreach ( $mappings as $mapping ) {
		$check_paths[] = $mapping['source'];
		$check_paths[] = $mapping['destination'];
	}
	$status_output = array();
	$status_args   = array( 'status', '--porcelain', '--untracked-files=all', '--' );
	$status_args   = array_merge( $status_args, array_values( array_unique( $check_paths ) ) );
	if ( 0 !== rename_result_files_git( $repository_root, $status_args, $status_output ) ) {
		rename_result_files_fail( "Could not check the Git status of the files to be changed.\n" . implode( PHP_EOL, $status_output ) );
	}
	if ( ! empty( $status_output ) ) {
		rename_result_files_fail(
			"Refusing to apply because a source, destination, or events-list.csv has existing Git changes:\n"
			. implode( PHP_EOL, $status_output )
		);
	}
}

printf( "%s: %d result file rename(s).\n", $apply ? 'Applying' : 'Dry run', count( $mappings ) );
foreach ( $mappings as $mapping ) {
	$source      = substr( $mapping['source'], strlen( 'data/results/' ) );
	$destination = substr( $mapping['destination'], strlen( 'data/results/' ) );
	printf(
		"  data/results/%s -> data/results/%s (%d event-list reference(s))\n",
		$source,
		$destination,
		$reference_counts[ $source ]
	);
}
if ( ! $apply ) {
	echo "No files changed. Re-run with --apply to perform these renames.\n";
	exit( 0 );
}

$original_hash = hash_file( 'sha256', $events_file );
$temporary_csv = tempnam( dirname( $events_file ), '.events-list-' );
if ( false === $temporary_csv ) {
	rename_result_files_fail( 'Could not create a temporary events-list.csv file.' );
}
$output_handle = fopen( $temporary_csv, 'w' );
if ( false === $output_handle ) {
	unlink( $temporary_csv );
	rename_result_files_fail( 'Could not write a temporary events-list.csv file.' );
}

if ( $has_bom ) {
	$events_rows[0][0] = "\xEF\xBB\xBF" . $events_header[0];
}
$write_ok = true;
foreach ( $events_rows as $row_index => $row ) {
	if ( 0 < $row_index && isset( $row[ $file_column ] ) ) {
		$path = trim( $row[ $file_column ] );
		foreach ( $mappings as $mapping ) {
			$source = substr( $mapping['source'], strlen( 'data/results/' ) );
			if ( $source === $path ) {
				$row[ $file_column ] = substr( $mapping['destination'], strlen( 'data/results/' ) );
				break;
			}
		}
	}
	if ( false === fputcsv( $output_handle, $row, ',', '"', '' ) ) {
		$write_ok = false;
		break;
	}
}
fclose( $output_handle );
if ( ! $write_ok ) {
	unlink( $temporary_csv );
	rename_result_files_fail( 'Could not write all rows to the temporary events-list.csv file.' );
}
chmod( $temporary_csv, fileperms( $events_file ) & 0777 );

$moved = array();
foreach ( $mappings as $mapping ) {
	$output = array();
	if ( 0 !== rename_result_files_git( $repository_root, array( 'mv', '--', $mapping['source'], $mapping['destination'] ), $output ) ) {
		unlink( $temporary_csv );
		rename_result_files_rollback( $repository_root, $moved );
		rename_result_files_fail( "Could not rename {$mapping['source']}:\n" . implode( PHP_EOL, $output ) );
	}
	$moved[] = $mapping;
}

if ( hash_file( 'sha256', $events_file ) !== $original_hash || ! rename( $temporary_csv, $events_file ) ) {
	if ( file_exists( $temporary_csv ) ) {
		unlink( $temporary_csv );
	}
	rename_result_files_rollback( $repository_root, $moved );
	rename_result_files_fail( 'Could not safely replace data/events-list.csv; attempted to roll back file renames.' );
}

$stage_output = array();
if ( 0 !== rename_result_files_git( $repository_root, array( 'add', '--', 'data/events-list.csv' ), $stage_output ) ) {
	rename_result_files_fail(
		"Renames and reference updates were applied, but events-list.csv could not be staged:\n"
		. implode( PHP_EOL, $stage_output )
	);
}

echo "Renames applied and events-list.csv references updated. All changes are staged by Git.\n";
