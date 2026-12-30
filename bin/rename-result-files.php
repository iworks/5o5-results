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

function rename_result_files_filename_matches( $filename ) {
	return 1 === preg_match(
		'/^[0-9]{4}(?:-[0-9]{2}-[0-9]{2})?\.[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)*(?:\.[A-Z]{3})?\.csv$/',
		$filename
	);
}

function rename_result_files_suggest( $path ) {
	$parts    = explode( '/', $path );
	$filename = end( $parts );
	$stem     = substr( $filename, 0, -4 );
	$auxiliary_suffixes = array( 'gear', 'gears', 'raw', 'schedule', 'old-points', 'ranking' );
	foreach ( $auxiliary_suffixes as $suffix ) {
		if ( preg_match( '/(?:^|[.-])' . preg_quote( $suffix, '/' ) . '$/', $stem ) ) {
			return array( false, 'auxiliary file suffix' );
		}
	}

	if ( preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})[.-](.+)$/', $stem, $matches ) ) {
		if ( ! checkdate( intval( $matches[2] ), intval( $matches[3] ), intval( $matches[1] ) ) ) {
			return array( false, 'invalid date prefix' );
		}
		$year   = $matches[1];
		$prefix = $matches[1] . '-' . $matches[2] . '-' . $matches[3];
		$body   = $matches[4];
	} elseif ( preg_match( '/^([0-9]{4})[.-](.+)$/', $stem, $matches ) ) {
		$year   = $matches[1];
		$prefix = $matches[1];
		$body   = $matches[2];
	} else {
		return array( false, 'cannot identify a four-digit year and event name' );
	}

	if ( $year !== $parts[0] ) {
		return array( false, 'filename year differs from its results folder' );
	}
	if ( 1 === preg_match( '/[^\x00-\x7F]/', $body ) ) {
		return array( false, 'non-ASCII event name needs manual review' );
	}
	if ( 1 === preg_match( '/^[0-9]+(?:-[0-9]+)*$/', $body ) ) {
		return array( false, 'filename does not include an event name' );
	}

	$country_code = '';
	if ( preg_match( '/[.-]([A-Z]{3})$/', $body, $matches ) ) {
		$country_code = $matches[1];
		$body         = substr( $body, 0, -strlen( $matches[0] ) );
	}

	$slugs = array();
	foreach ( explode( '.', $body ) as $part ) {
		$slug = strtolower( $part );
		$slug = preg_replace( '/[^a-z0-9-]+/', '-', $slug );
		$slug = trim( preg_replace( '/-+/', '-', $slug ), '-' );
		if ( '' !== $slug ) {
			$slugs[] = $slug;
		}
	}
	if ( empty( $slugs ) ) {
		return array( false, 'cannot create an event slug' );
	}

	$new_filename = $prefix . '.' . implode( '.', $slugs );
	if ( '' !== $country_code ) {
		$new_filename .= '.' . $country_code;
	}
	$new_filename .= '.csv';
	if ( ! rename_result_files_filename_matches( $new_filename ) ) {
		return array( false, 'automatic name does not match the recommended convention' );
	}

	return array( implode( '/', array_slice( $parts, 0, -1 ) ) . '/' . $new_filename, '' );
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

$mode = isset( $argv[1] ) ? $argv[1] : '';
if ( ! in_array( $mode, array( '--dry-run', '--run' ), true ) || 2 !== count( $argv ) ) {
	fwrite( STDERR, "Usage: php bin/rename-result-files.php --dry-run|--run\n" );
	exit( 1 );
}

$repository_root = dirname( __DIR__ );
$events_file     = $repository_root . '/data/events-list.csv';
$results_root    = $repository_root . '/data/results';
$real_results    = realpath( $results_root );
if ( ! is_file( $events_file ) || ! is_dir( $results_root ) || false === $real_results ) {
	rename_result_files_fail( 'Could not find data/events-list.csv or data/results/.' );
}

$root_output = array();
if ( 0 !== rename_result_files_git( $repository_root, array( 'rev-parse', '--show-toplevel' ), $root_output ) ) {
	rename_result_files_fail( "This tool must run inside a Git working tree.\n" . implode( PHP_EOL, $root_output ) );
}
$git_root = realpath( trim( implode( PHP_EOL, $root_output ) ) );
if ( false === $git_root || $git_root !== realpath( $repository_root ) ) {
	rename_result_files_fail( 'Could not identify the repository root.' );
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

$reference_counts = array();
foreach ( array_slice( $events_rows, 1 ) as $row ) {
	$path = isset( $row[ $file_column ] ) ? trim( $row[ $file_column ] ) : '';
	if ( '' !== $path ) {
		$reference_counts[ $path ] = isset( $reference_counts[ $path ] ) ? $reference_counts[ $path ] + 1 : 1;
	}
}

$tracked_output = array();
if ( 0 !== rename_result_files_git( $repository_root, array( 'ls-files', '--', 'data/results/' ), $tracked_output ) ) {
	rename_result_files_fail( "Could not list tracked result files.\n" . implode( PHP_EOL, $tracked_output ) );
}
$tracked_files = array_fill_keys( $tracked_output, true );

$rename_candidates = array();
$skipped           = array();
$iterator          = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $results_root, FilesystemIterator::SKIP_DOTS )
);
foreach ( $iterator as $file ) {
	if ( ! $file->isFile() || 'csv' !== strtolower( $file->getExtension() ) ) {
		continue;
	}
	$source = str_replace(
		DIRECTORY_SEPARATOR,
		'/',
		substr( $file->getPathname(), strlen( $results_root ) + 1 )
	);
	if ( '_blank.csv' === $source ) {
		continue;
	}
	if ( rename_result_files_filename_matches( basename( $source ) ) ) {
		$source_parts = explode( '/', $source );
		$year         = array();
		if ( preg_match( '/^([0-9]{4})/', basename( $source ), $year ) && $year[1] !== $source_parts[0] ) {
			$skipped[ $source ] = 'filename year differs from its results folder';
		}
		continue;
	}

	$real_directory = realpath( dirname( $file->getPathname() ) );
	if (
		$file->isLink()
		|| false === $real_directory
		|| 0 !== strpos( $real_directory, $real_results . DIRECTORY_SEPARATOR )
	) {
		$skipped[ $source ] = 'not a regular file inside data/results';
		continue;
	}
	if ( ! isset( $tracked_files[ 'data/results/' . $source ] ) ) {
		$skipped[ $source ] = 'file is not tracked by Git';
		continue;
	}

	list( $destination, $reason ) = rename_result_files_suggest( $source );
	if ( false === $destination ) {
		$skipped[ $source ] = $reason;
		continue;
	}
	if ( $source === $destination ) {
		$skipped[ $source ] = 'automatic name is unchanged';
		continue;
	}
	$rename_candidates[] = array(
		'source'      => 'data/results/' . $source,
		'destination' => 'data/results/' . $destination,
		'references'  => isset( $reference_counts[ $source ] ) ? $reference_counts[ $source ] : 0,
	);
}

usort(
	$rename_candidates,
	function ( $left, $right ) {
		return strcmp( $left['source'], $right['source'] );
	}
);

$destination_counts = array();
foreach ( $rename_candidates as $candidate ) {
	$destination_counts[ $candidate['destination'] ] = isset( $destination_counts[ $candidate['destination'] ] )
		? $destination_counts[ $candidate['destination'] ] + 1
		: 1;
}
$safe_candidates = array();
foreach ( $rename_candidates as $candidate ) {
	$destination_path = $repository_root . '/' . $candidate['destination'];
	if ( file_exists( $destination_path ) || is_link( $destination_path ) ) {
		$skipped[ substr( $candidate['source'], strlen( 'data/results/' ) ) ] = 'destination already exists';
		continue;
	}
	if ( 1 < $destination_counts[ $candidate['destination'] ] ) {
		$skipped[ substr( $candidate['source'], strlen( 'data/results/' ) ) ] = 'multiple files map to the same destination';
		continue;
	}
	$safe_candidates[] = $candidate;
}
ksort( $skipped );

if ( '--run' === $mode && ! empty( $safe_candidates ) ) {
	$check_paths = array( 'data/events-list.csv' );
	foreach ( $safe_candidates as $candidate ) {
		$check_paths[] = $candidate['source'];
		$check_paths[] = $candidate['destination'];
	}
	$status_output = array();
	$status_args   = array( 'status', '--porcelain', '--untracked-files=all', '--' );
	$status_args   = array_merge( $status_args, array_values( array_unique( $check_paths ) ) );
	if ( 0 !== rename_result_files_git( $repository_root, $status_args, $status_output ) ) {
		rename_result_files_fail( "Could not check the Git status of the files to be changed.\n" . implode( PHP_EOL, $status_output ) );
	}
	if ( ! empty( $status_output ) ) {
		rename_result_files_fail(
			"Refusing to run because a source, destination, or events-list.csv has existing Git changes:\n"
			. implode( PHP_EOL, $status_output )
		);
	}
}

printf( "%s: %d rename(s), %d skipped file(s).\n", $mode, count( $safe_candidates ), count( $skipped ) );
foreach ( $safe_candidates as $candidate ) {
	printf(
		"RENAME %s -> %s; update %d events-list.csv row(s)\n",
		$candidate['source'],
		$candidate['destination'],
		$candidate['references']
	);
}
foreach ( $skipped as $source => $reason ) {
	printf( "SKIP data/results/%s: %s\n", $source, $reason );
}
if ( '--dry-run' === $mode ) {
	echo "No files changed. Run with --run to apply the listed renames.\n";
	exit( 0 );
}
if ( empty( $safe_candidates ) ) {
	echo "No safe renames to apply.\n";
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
		foreach ( $safe_candidates as $candidate ) {
			$source = substr( $candidate['source'], strlen( 'data/results/' ) );
			if ( $source === $path ) {
				$row[ $file_column ] = substr( $candidate['destination'], strlen( 'data/results/' ) );
				break;
			}
		}
	}
	if ( false === fputcsv( $output_handle, $row, ',', '"', '' ) ) {
		$write_ok = false;
		break;
	}
}
if ( ! fclose( $output_handle ) ) {
	$write_ok = false;
}
if ( ! $write_ok ) {
	unlink( $temporary_csv );
	rename_result_files_fail( 'Could not write all rows to the temporary events-list.csv file.' );
}
$events_permissions = fileperms( $events_file );
if ( false === $events_permissions || ! chmod( $temporary_csv, $events_permissions & 0777 ) ) {
	unlink( $temporary_csv );
	rename_result_files_fail( 'Could not preserve the permissions of data/events-list.csv.' );
}

$moved = array();
foreach ( $safe_candidates as $candidate ) {
	$output = array();
	if (
		0 !== rename_result_files_git(
			$repository_root,
			array( 'mv', '--', $candidate['source'], $candidate['destination'] ),
			$output
		)
	) {
		unlink( $temporary_csv );
		rename_result_files_rollback( $repository_root, $moved );
		rename_result_files_fail( "Could not rename {$candidate['source']}:\n" . implode( PHP_EOL, $output ) );
	}
	$moved[] = $candidate;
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

echo "Renames and events-list.csv updates are applied and staged by Git.\n";
