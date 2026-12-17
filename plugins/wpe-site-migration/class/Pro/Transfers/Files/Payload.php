<?php

namespace DeliciousBrains\WPMDB\Pro\Transfers\Files;

use DeliciousBrains\WPMDB\Common\Filesystem\Filesystem;
use DeliciousBrains\WPMDB\Common\Migration\MigrationHelper;
use DeliciousBrains\WPMDB\Common\MigrationPersistence\Persistence;
use DeliciousBrains\WPMDB\Common\MigrationState\Migrations\CurrentMigrationState;
use DeliciousBrains\WPMDB\Common\MigrationState\StateFactory;
use DeliciousBrains\WPMDB\Common\Transfers\Files\Chunker;
use DeliciousBrains\WPMDB\Common\Transfers\Files\Transport\TransportedFileResult;
use DeliciousBrains\WPMDB\Common\Transfers\Files\Transport\TransportedFileStatus;
use DeliciousBrains\WPMDB\Common\Transfers\Files\Util;
use DeliciousBrains\WPMDB\Data\Stage;
use DeliciousBrains\WPMDB\Pro\Transfers\Sender;
use Exception;
use WP_Error;

/**
 * Class Payload
 *
 * @package WPMDB\Transfers\Files
 *
 * @phpstan-import-type StageName from Stage
 */
class Payload {
	/**
	 * @var Util
	 */
	public $util;

	/**
	 * @var Chunker
	 */
	public $chunker;

	/**
	 * @var Filesystem
	 */
	public $filesystem;

	/**
	 * @var StagedChunker
	 */
	public $staged_chunker;

	const PART_SUFFIX = '.part';

	public function __construct(
		Util $util,
		Chunker $chunker,
		Filesystem $filesystem,
		StagedChunker $staged_chunker
	) {
		$this->util           = $util;
		$this->chunker        = $chunker;
		$this->filesystem     = $filesystem;
		$this->staged_chunker = $staged_chunker;

		add_filter( 'wpmdb_migration_stats', [ $this, 'filter_migration_stats' ] );
	}

	/**
	 *
	 * Create a payload string based on an array of file data.
	 *
	 * Write string to $stream resource
	 *
	 * @param array    $file
	 * @param array    $meta_data
	 * @param resource $stream
	 * @param string   $file_path
	 *
	 * @return null|WP_Error
	 */
	public function assemble_payload( $file, $meta_data, &$stream, $file_path ) {
		if ( ! file_exists( $file['absolute_path'] ) ) {
			return new WP_Error(
				'wpmdb-file_transfer-payload_file_missing',
				sprintf( __( 'File does not exist - %s', 'wp-migrate-db' ), $file['absolute_path'] )
			);
		}

		$file_name          = $file['name'];
		$file['type']       = 'file';
		$file['md5']        = md5_file( $file['absolute_path'] );
		$file['chunk_size'] = isset( $file['chunk_path'] ) ? filesize( $file['chunk_path'] ) : null;
		$file['encoded']    = true;

		if ( ! isset( $file['size'] ) ) {
			$file['size'] = filesize( $file['absolute_path'] );
		}

		$meta_data['file'] = $file + $meta_data['file'];

		$content = Sender::$start_meta . $file_name . "\n";
		$content .= json_encode( $meta_data ) . "\n";
		$content .= Sender::$end_meta . $file_name . "\n";
		$content .= Sender::$start_payload . $file_name . "\n";

		// Write first chunk of content to the payload
		if ( false === fwrite( $stream, $content ) ) {
			return new WP_Error(
				'wpmdb-file_transfer-payload_file_write_start_error',
				__( 'Unable to write to payload file.', 'wp-migrate-db' )
			);
		}

		$file_stream = fopen( $file_path, 'rb' );

		if ( false === $file_stream ) {
			return new WP_Error(
				'wpmdb-file_transfer-payload_file_open_error',
				sprintf( __( 'Unable to open file %s', 'wp-migrate-db' ), $file_path )
			);
		}

		// Skirts memory limits by copying stream to stream - writes directly to stream
		stream_copy_to_stream( $file_stream, $stream );

		$content = "\n" . Sender::$end_payload . $file_name;
		$content .= "\n" . Sender::$end_sig . "\n";

		if ( false === fwrite( $stream, $content ) ) {
			return new WP_Error(
				'wpmdb-file_transfer-payload_file_write_end_error',
				__( 'Unable to write to payload file.', 'wp-migrate-db' )
			);
		}

		fclose( $file_stream );

		return null;
	}

	/**
	 * Create the payload file ready for transfer.
	 *
	 * @param array $file_list
	 * @param array $state_data
	 * @param int   $bottleneck
	 *
	 * @return resource|array|WP_Error
	 */
	public function create_payload( $file_list, $state_data, $bottleneck ) {
		$handle = Util::tmpfile();

		if ( empty( $handle ) ) {
			return new WP_Error(
				'wpmdb-file_transfer-payload_file_create_error',
				__( 'Unable to create payload file.', 'wp-migrate-db' )
			);
		}

		$count               = 0;
		$sent                = [];
		$payload_contents    = [];
		$chunked             = [];
		$chunking            = false;
		$chunks              = 0;
		$size_modified_count = 0;
		$files_modified      = [];

		foreach ( $file_list as $key => $file ) {
			if ( ! $this->filesystem->is_site_file( $file['absolute_path'] ) ) {
				// Don't reveal the file path in the response. This is a
				// security-cautious approach that prevents malicious bulk
				// file requests being able to reveal which directories exist.
				error_log( 'Denying migration of a file outside of WordPress directories: ' . $file['absolute_path'] );
				return new WP_Error(
					'wpmdb_non_site_file_requested_for_payload',
					__( 'Unable to migrate file - check debug log for details.', 'wp-migrate-db' )
				);
			}

			// Info on fopen() stream
			$fstat = fstat( $handle );
			//get current size to see if it has changed since init
			$current_size = $this->filesystem->filesize( $file['absolute_path'] );
			if ( $current_size !== $file['size'] ) {
				$file['size']     = $current_size;
				$files_modified[] = $file['absolute_path'];
				$size_modified_count++;
			}
			$added_size = $fstat['size'] + $file['size'];

			// If the filesize is less than the bottleneck and adding the file to the payload would push it over the $bottleneck
			// OR the payload already has stuff in it and the next file is a file larger than the bottleneck
			if (
				( $file['size'] < $bottleneck && $added_size >= $bottleneck ) ||
				( 0 !== $fstat['size'] && $file['size'] >= $bottleneck )
			) {
				break;
			}

			$data = [
				'file'  => $file,
				'stage' => $state_data['stage'],
			];

			$file_path = $file['absolute_path'];
			$file_size = filesize( $file_path );

			//Push and file is too large
			if ( $file_size >= $bottleneck && 'push' === $state_data['intent'] ) {
				$chunks   = ceil( $file_size / $bottleneck );
				$chunking = true;
			}

			list( $chunked, $file, $file_path, $chunk_data ) = $this->maybe_get_chunk_data(
				$state_data,
				$bottleneck,
				$chunking,
				$file_path,
				$file,
				$chunks
			);

			$result = $this->assemble_payload( $file, $data, $handle, $file_path );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$sent[] = $file;

			// $payload_contents is used for payload checksum calculation
			// and chunk_number is being incremented on every stage processing iteration
			// which would throw off the md5 value even if it's the same payload, so unsetting it here for more reliable values.
			unset( $file['chunk_number'] );
			$payload_contents[] = $file;
			$count++;
		}

		// Store payload retries in the state.
		$this->record_payload_retries_state( $payload_contents );

		//track number of modified file sizes
		if ( $size_modified_count > 0 ) {
			$this->track_migration_stats( $size_modified_count, $files_modified );
		}

		if ( 'pull' === $state_data['intent'] ) {
			$handle = $this->assemble_payload_metadata( $count, $sent, $handle );

			if ( is_wp_error( $handle ) ) {
				return $handle;
			}
		}

		if ( false === fwrite( $handle, "\n" . Sender::$end_bucket ) ) {
			return new WP_Error(
				'wpmdb-file_transfer-payload_file_write_end_marker_error',
				__( 'Unable to write to payload file.', 'wp-migrate-db' )
			);
		}

		if ( 'push' === $state_data['intent'] ) {
			return array( $count, $sent, $handle, $chunked, $file, $chunk_data );
		}

		return $handle;
	}

	/**
	 * Add stats to tracking.
	 *
	 * @param int   $size_modified_count
	 * @param array $files_modified
	 *
	 * @return bool
	 **/
	private function track_migration_stats( $size_modified_count, $files_modified ) {
		$migration_stats = Persistence::getMigrationStats();

		$existing_count = is_array( $migration_stats ) && array_key_exists( 'files_size_modified', $migration_stats )
			? $migration_stats['file_size_modified']
			: 0;

		$migration_stats['files_size_modified'] = $existing_count + $size_modified_count;

		$existing_files = is_array( $migration_stats ) && array_key_exists( 'files_modified', $migration_stats )
			? $migration_stats['files_modified']
			: [];

		$migration_stats['files_modified'] = array_slice( array_merge( $existing_files, $files_modified ), 0, 10 );

		return Persistence::storeMigrationStats( $migration_stats );
	}

	/**
	 * Maybe create chunked data.
	 *
	 * @param array  $state_data
	 * @param int    $bottleneck
	 * @param bool   $chunking
	 * @param string $file_path
	 * @param array  $file
	 * @param int    $chunks
	 *
	 * @return array
	 */
	public function maybe_get_chunk_data( $state_data, $bottleneck, $chunking, $file_path, $file, $chunks ) {
		if ( ! $chunking ) {
			return array( false, $file, $file_path, [] );
		}
		// Checks if current migration is a 'push' and if the file is too large to transfer
		list( $chunked, $chunk_data ) = $this->chunker->chunk_it(
			$state_data,
			$bottleneck,
			$file_path,
			$file,
			$chunks
		);

		if ( $chunked && false !== $chunked['chunked'] ) {
			$file      = $chunked['file'];
			$file_path = $chunked['file_path'];
		}

		return array( $chunked, $file, $file_path, $chunk_data );
	}

	/**
	 * This is called when an error has occurred during a file transfer.
	 *
	 * It returns true if this particular error state should cause the migration to end.
	 *
	 * @param string                         $dest
	 * @param array                          $meta
	 * @param string                         $intent
	 * @param StageName                      $stage
	 * @param TransportedFileResult|WP_Error $result
	 *
	 * @return boolean
	 */
	private function shouldEndMigrationOnFileTransferError( $dest, $meta, $intent, $stage, $result ) {
		$shouldEndMigration = true;

		// Off-by-one errors occur in some environments with virtual filesystems so we
		// keep going. But only for media files - we don't want to risk breaking a site
		// with a broken PHP file in a plugin or theme.
		if ( is_a( $result, TransportedFileResult::class ) &&
			 $result->status === TransportedFileStatus::FILE_SIZE_OFF_BY_ONE &&
			 $stage === Stage::MEDIA_FILES ) {
			$shouldEndMigration = false;
		}

		return apply_filters( 'wpmdb_should_end_migration_on_file_transfer_error',
			$shouldEndMigration,
			$dest,
			$meta,
			$intent,
			$stage,
			$result );
	}

	/**
	 * Finalize a fully received chunked file: merge per-chunk fragments or rename the `.part` file (and verify).
	 *
	 * @param array  $state_data
	 * @param array  $meta       Payload meta for the completed file.
	 * @param string $dest       Full path to last chunk (`.part` for classic receive; ignored when using fragment staging).
	 *
	 * @return TransportedFileResult
	 */
	private function complete_chunked_file_receive( $state_data, $meta, $dest ) {
		if ( ! $this->staged_chunker->should_use_staged_chunker() ) {
			return $this->rename_part_file( $dest, $meta );
		}

		// Use staged chunker
		$final_path = $this->prepare_final_path_for_fragment_merge( $state_data, $meta );

		if ( is_wp_error( $final_path ) ) {
			return TransportedFileResult::from_wp_error( $dest, $final_path );
		}

		$merged = $this->staged_chunker->merge_staged_chunks_from_payload_meta( $state_data, $meta, $final_path );

		if ( is_wp_error( $merged ) ) {
			return TransportedFileResult::from_wp_error( $dest, $merged );
		}

		$verified = $this->verify_file_from_payload( $final_path, $meta );

		if ( $verified->is_error() ) {
			$this->filesystem->unlink( $final_path );
		}

		return $verified;
	}

	/**
	 * Resolve final path and ensure its parent directory exists.
	 *
	 * @param array $state_data
	 * @param array $meta
	 *
	 * @return string|WP_Error
	 */
	public function prepare_final_path_for_fragment_merge( $state_data, $meta ) {
		$final_path = $this->assemble_filepath_from_payload( $state_data, $meta );

		$final_dir = \dirname( $final_path );

		if ( ! is_dir( $final_dir ) ) {
			$mkdir = $this->create_directory( $final_dir );

			if ( is_wp_error( $mkdir ) ) {
				return $mkdir;
			}
		}

		return $final_path;
	}

	/**
	 * Read payload line by line and parse out contents.
	 *
	 * This can return:
	 *  - A WP_Error in a number of different error cases
	 *  - [Pull migration only] An array of data based on the bucket_meta
	 *  - An array of TransportedFileResult or an array representing the
	 *    bucket meta for a push migration
	 *
	 * @param array    $state_data
	 * @param resource $stream
	 *
	 * @return array<TransportedFileResult>|array|WP_Error
	 */
	public function process_payload( $state_data, $stream ) {
		$is_meta        = false;
		$is_payload     = false;
		$end_payload    = false;
		$is_skipped     = false;
		$is_bucket_meta = false;
		$bucket_meta    = false;
		$handle         = null;
		$meta           = [];

		$results_to_return = [];

		// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Intentional assignment in loop condition
		while ( ( $line = fgets( $stream ) ) !== false ) {
			if ( false !== strpos( $line, Sender::$start_meta ) ) {
				$is_meta = true;
				continue;
			}

			if ( $is_meta ) {
				$meta    = json_decode( $line, true );
				$is_meta = false;
				continue;
			}

			if ( false !== strpos( $line, Sender::$start_payload ) ) {
				$is_payload = true;

				//For pulls, we're not chunking so use the full filesize, for push check if a chunk size exists, otherwise use the full filesize.
				$filesize = ! empty( $meta['file']['chunk_size'] ) ? $meta['file']['chunk_size'] : $meta['file']['size'];

				$destination_filepath = $this->assemble_filepath_from_payload( $state_data, $meta );

				if ( is_wp_error( $destination_filepath ) ) {
					return $destination_filepath;
				}

				// If handling part of chunked file, use final destination file name for skip test.
				if ( ! empty( $meta['file']['chunked'] ) && $this->has_part_suffix( $destination_filepath ) ) {
					$destination_filepath = $this->trim_part_suffix( $destination_filepath );
				}

				//If the final destination file already exists, skip it.
				if (
					is_numeric( $filesize ) &&
					is_file( $destination_filepath )
				) {
					$verify_result = $this->verify_file_from_payload( $destination_filepath, $meta );
					if ( $verify_result->is_not_error() ) {
						// File already exists - skip it!
						$is_skipped            = true;
						$verify_result->status = TransportedFileStatus::FILE_SKIPPED;
						$results_to_return[]   = $verify_result;
						fseek( $stream, $filesize, SEEK_CUR );
						continue;
					}
				}

				$dest_and_handle = $this->get_handle_from_metadata( $state_data, $meta );

				if ( is_wp_error( $dest_and_handle ) ) {
					return $dest_and_handle;
				}

				list( $dest, $handle ) = $dest_and_handle;

				if ( ! is_resource( $handle ) ) {
					return new WP_Error(
						'wpmdb-file_transfer-resource_handle_from_metadata_error',
						__( 'Could not create resource handle for payload from metadata.', 'wp-migrate-db' )
					);
				}

				// maybe we can stream the file without buffering
				if ( is_numeric( $filesize ) ) {
					// set up stream copy here
					$streamed_bytes = stream_copy_to_stream( $stream, $handle, $filesize );
					if ( false === $streamed_bytes ) {
						error_log( 'Could not copy stream data to file. ' . print_r( $dest, true ) );

						return new WP_Error(
							'wpmdb-file_transfer-stream_write_error',
							sprintf( __( 'Could not copy stream data to file. File name: %s', 'wp-migrate-db' ), $dest )
						);
					}
					// yay! we did it. Next loop gets the end of payload
					continue;
				}

				//We couldn't determine the filesize so let's bail
				error_log( 'Could not determine payload filesize: ' . print_r( $dest, true ) );

				return new WP_Error(
					'wpmdb-file_transfer-payload_filesize_read_error',
					sprintf( __( 'Could not determine payload filesize. File name: %s', 'wp-migrate-db' ), $dest )
				);
			}

			// If we're skipping a file, jump to the end of the payload
			if ( $is_payload && $is_skipped ) {
				$is_payload  = false;
				$end_payload = true;
				continue;
			}

			if ( $is_payload ) {
				/**
				 * Since we're in a large while loop we need to check if a file's payload
				 * has been read entirely. Files are added to the payload line by line so they
				 * need to read line by line. Sender::$end_payload is the deliminator to say that
				 * a file's contents ends _within_ the payload.
				 */
				if ( false !== strpos( $line, Sender::$end_payload ) ) {
					// Trim trailing newline from end of the created file, thanks fgets()...
					$stat = fstat( $handle );
					if ( false !== $stat && isset( $stat['size'] ) && $stat['size'] > 0 ) {
						ftruncate( $handle, $stat['size'] - 1 );
					}

					fclose( $handle );

					$is_payload  = false;
					$end_payload = true;
					continue;
				}

				$result = $this->create_file_by_line( $line, $handle, $meta['file'] );

				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}

			if ( $end_payload ) {
				if ( ! $is_skipped ) {
					if ( $this->is_chunked( $meta ) ) {
						if ( isset( $meta['file']['bytes_offset'], $meta['file']['size'] ) && ( (int) $meta['file']['bytes_offset'] === (int) $meta['file']['size'] ) ) {
							// Chunking complete
							$rename_result = $this->complete_chunked_file_receive( $state_data, $meta, $dest );

							if ( $rename_result->is_error() && $this->shouldEndMigrationOnFileTransferError(
								$dest,
								$meta,
								$state_data['intent'],
								$state_data['stage'],
								$rename_result ) ) {
								// Return error to stop the migration
								return new WP_Error(
									$rename_result->error_code,
									$rename_result->error_message
								);
							} else {
								$results_to_return[] = $rename_result;
							}
						}
					} else {
						$result = $this->verify_file_from_payload( $dest, $meta );

						if ( ! $result->is_not_error() && $this->shouldEndMigrationOnFileTransferError(
								$dest,
								$meta,
								$state_data['intent'],
								$state_data['stage'],
								$result ) ) {
							// Return error to stop the migration
							return new WP_Error(
								$result->error_code,
								$result->error_message
							);
						} else {
							// Add to the results array
							$results_to_return[] = $result;
						}
					}
				}

				$is_skipped  = false;
				$end_payload = false;
				continue;
			}

			/**
			 * Bucket meta is information about what's in the payload.
			 *
			 * Presently this includes a count of how many files it contains and
			 * file information from Filesystem::get_file_info() about each file within.
			 *
			 * This is only used in Pull migrations.
			 *
			 */
			if ( false !== strpos( $line, Sender::$start_bucket_meta ) ) {
				$is_bucket_meta = true;
				continue;
			}

			if ( $is_bucket_meta ) {
				$bucket_meta    = json_decode( $line, true );
				$is_bucket_meta = false;
				continue;
			}

			if ( false !== strpos( $line, Sender::$end_bucket ) ) {
				if ( 'pull' === $state_data['intent'] ) {
					return $bucket_meta;
				} else {
					return $results_to_return;
				}
			}
		}

		// If we get here then the stream ended without an end-bucket marker.
		return new WP_Error(
			'wpmdb-file_transfer-incomplete_file_transport_payload_error',
			__( 'Incomplete file payload was sent.', 'wp-migrate-db' )
		);
	}

	/**
	 * Verify that a file from the payload was saved to disk correctly.
	 *
	 * @param string $dest
	 * @param array  $meta
	 *
	 * @return TransportedFileResult
	 */
	public function verify_file_from_payload( $dest, $meta ) {
		// The result object that we will return at the end.
		$result = new TransportedFileResult( $dest );

		// Verify size of file matches what it's supposed to be.
		$filesize_difference_in_bytes = $this->util->check_file_size( $dest, (int) $meta['file']['size'] );

		if ( is_wp_error( $filesize_difference_in_bytes ) ) {
			$result->status = TransportedFileStatus::FILE_OTHER_ERROR;
			$result->error_code = $filesize_difference_in_bytes->get_error_code();
			$result->error_message = $filesize_difference_in_bytes->get_error_message();

			return $result;
		}

		if ( $filesize_difference_in_bytes !== 0 ) {
			$result->filesize_difference_in_bytes = $filesize_difference_in_bytes;
			if ( abs( $filesize_difference_in_bytes ) === 1 ) {
				$result->status = TransportedFileStatus::FILE_SIZE_OFF_BY_ONE;
			} else {
				$result->status = TransportedFileStatus::FILE_SIZE_OFF_BY_MANY;
			}

			$result->error_code = 'wpmdb-file_transfer-verify_file_size_error';

			$result->error_message = sprintf(
				__(
					'File size of source and destination do not match: <br>%1$s<br>Destination size: %2$s, Local size: %3$s',
					'wp-migrate-db'
				),
				$dest,
				filesize( $dest ),
				$meta['file']['size']
			);

			return $result;
		}

		$md5 = md5_file( $dest );

		if ( $meta['file']['md5'] !== $md5 ) {
			$result->status = TransportedFileStatus::FILE_HASH_MISMATCH;
			$result->error_code = 'wpmdb-file_transfer-verify_file_hash_error';

			$result->error_message = sprintf(
				__( 'File MD5\'s do not match for file: %1$s<br>Local MD5: %2$s Remote MD5: %3$s', 'wp-migrate-db' ),
				$dest,
				$md5,
				$meta['file']['md5']
			);

			return $result;
		}

		return $result;
	}

	/**
	 * Give a line of data from fgets() write to a previously created resource(stream).
	 *
	 * @param string   $line
	 * @param resource $handle
	 * @param array    $file_data
	 *
	 * @return bool|WP_Error
	 */
	public function create_file_by_line( $line, $handle, $file_data ) {
		if ( ! $handle || false === fwrite( $handle, $line ) ) {
			error_log( 'Could not write line to file. ' . print_r( $file_data, true ) );

			return new WP_Error(
				'wpmdb-file_transfer-write_line_error',
				sprintf( __( 'Could not write line to file. File name: %s', 'wp-migrate-db' ), $file_data['name'] )
			);
		}

		return false;
	}

	/**
	 * Whether the payload file meta marks this transfer as chunked receive (`file.chunked === true`).
	 *
	 * @param array $meta Payload file meta.
	 *
	 * @return bool
	 */
	private function is_chunked( $meta ) {
		return isset( $meta['file']['chunked'] ) && true === $meta['file']['chunked'];
	}

	/**
	 * Gets the full path for the payload to be written to.
	 *
	 * @param array $state_data
	 * @param array $meta
	 * @param bool  $for_received_payload_write Pass true when resolving the write path for incoming payload data (e.g. opening the receive stream). Enables staged chunk fragment paths when applicable.
	 *
	 * @return string
	 */
	public function assemble_filepath_from_payload( $state_data, $meta, $for_received_payload_write = false ) {
		$use_staged_write = $this->is_chunked( $meta ) && $this->staged_chunker->should_use_staged_chunker();

		if ( $for_received_payload_write && $use_staged_write ) {
			return $this->staged_chunker->chunk_path_from_receive_meta( $state_data, $meta );
		}

		$stage = $state_data['stage'];

		$file = $this->get_payload_relative_destination_file( $state_data, $meta );

		if ( $this->is_chunked( $meta ) && ! $use_staged_write ) {
			$file .= self::PART_SUFFIX;
		}

		$dest = Util::get_temp_dir( $stage ) . $file;
		if ( $stage === Stage::MEDIA_FILES ) {
			// Filtered by MST
			$uploads = apply_filters( 'wpmdb_mf_destination_uploads', Util::get_wp_uploads_dir(), $state_data );
			$dest    = $uploads . $file;
		}

		return $dest;
	}

	/**
	 * Destination file path relative to uploads dir (MST-adjusted for media), without .part suffix.
	 *
	 * Normally has a leading `/`, but that's dependent on the source sending it that way.
	 *
	 * @param array $state_data
	 * @param array $meta
	 *
	 * @return string
	 */
	private function get_payload_relative_destination_file( $state_data, $meta ) {
		$file = $this->filesystem->slash_one_direction( $meta['file']['relative_path'] );

		if ( Stage::MEDIA_FILES === $state_data['stage'] ) {
			$file = apply_filters( 'wpmdb_mf_destination_file', $file, $state_data );
		}

		return $file;
	}

	/**
	 * Get the full file path and an open file handle for the payload being transferred.
	 *
	 * The method will attempt to make the directory the file should be in if it does
	 * not already exist.
	 *
	 * @param array $state_data
	 * @param array $meta
	 *
	 * @return array{string,resource}|WP_Error An array of 'dest' (the full filepath) and 'handle' (the file handle)
	 */
	public function get_handle_from_metadata( $state_data, $meta ) {
		$dest = $this->assemble_filepath_from_payload( $state_data, $meta, true );

		if ( ! $this->filesystem->is_site_file( $dest ) ) {
			$msg = __( 'Filepath is invalid', 'wp-migrate-db' );
			return new WP_Error( 'wpmdb-file_transfer-invalid_path_error', $msg );
		}

		$dirname = \dirname( $dest );

		if ( ! is_dir( $dirname ) ) {
			$result = $this->create_directory( $dirname );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		// If the file already exists, it can be written even if it's in a
		// read-only directory. So only check directory is writeable if
		// the file needs to be created.
		if ( ! file_exists( $dest ) ) {
			$result = $this->check_directory_is_writable( $dirname, $dest );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		$result = $this->check_file_is_writable( $dest );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $this->is_chunked( $meta ) && $this->staged_chunker->should_use_staged_chunker() ) {
			$mode = 'w+b';
		} else {
			$mode = isset( $meta['file']['chunked'] ) ? 'a+b' : 'w+b';

			// Files need to be deleted before hand when running media stage because they are copied in place
			// 'w' fopen() mode truncates the file before opening to write
			if (
				isset( $meta['file']['chunked'] ) && $meta['file']['chunk_number'] === 1 ||
				! isset( $meta['file']['chunked'] )
			) {
				$mode = 'w+b';
			}
		}

		$handle = fopen( $dest, $mode );

		if ( false === $handle ) {
			$last_error = error_get_last();
			$reason     = ! empty( $last_error['message'] ) ? $last_error['message'] : __( 'unknown error', 'wp-migrate-db' );
			$msg        = sprintf(
				__( 'Could not open file for writing: %1$s. Reason: %2$s', 'wp-migrate-db' ),
				$dest,
				$reason
			);
			return new WP_Error( 'wpmdb-file_transfer-file_open_error', $msg );
		}

		return array( $dest, $handle );
	}

	/**
	 * Add metadata to the payload.
	 *
	 * @param int      $count
	 * @param array    $sent
	 * @param resource $handle
	 *
	 * @return resource|WP_Error
	 */
	public function assemble_payload_metadata( $count, $sent, $handle ) {
		// Information about what's in the payload, number of files and an array of file data about the files included
		$bucket_meta = json_encode( compact( 'count', 'sent' ) );

		$bucket_meta_content = Sender::$start_bucket_meta . "\n";
		$bucket_meta_content .= $bucket_meta . "\n";
		$bucket_meta_content .= Sender::$end_bucket_meta;

		if ( false === fwrite( $handle, $bucket_meta_content ) ) {
			return new WP_Error(
				'wpmdb-file_transfer-write_payload_file_error',
				__( 'Unable to write to payload file.', 'wp-migrate-db' )
			);
		}

		return $handle;
	}

	/**
	 * Rename a file part.
	 *
	 * @param string $dest
	 * @param array  $meta
	 *
	 * @return TransportedFileResult
	 */
	public function rename_part_file( $dest, $meta ) {
		$result = new TransportedFileResult( $dest );

		// Make sure part file has expected suffix.
		if ( ! $this->has_part_suffix( $dest ) ) {
			$result->status = TransportedFileStatus::FILE_OTHER_ERROR;
			$result->error_code = 'wpmdb_chunk_file_rename_failed';
			$result->error_message = sprintf( __( 'Part file missing expected suffix %s', 'wp-migrate-db' ), $dest );
			return $result;
		}

		// Strip part suffix off end of file.
		$original_filename = $this->trim_part_suffix( $dest );

		if ( $this->filesystem->file_exists( $original_filename ) ) {
			$this->filesystem->unlink( $original_filename );
		}

		$renamed = rename( $dest, $original_filename );

		if ( ! $renamed ) {
			$result->status = TransportedFileStatus::FILE_OTHER_ERROR;
			$result->error_code = 'wpmdb_chunk_file_rename_failed';
			$result->error_message = sprintf( __( 'Unable to rename part file %s', 'wp-migrate-db' ), $dest );
			return $result;
		}

		return $this->verify_file_from_payload( $original_filename, $meta );
	}

	/**
	 * Filters migration stats with payload related data.
	 *
	 * @handles wpmdb_migration_stats
	 *
	 * @param array $migration_stats
	 *
	 * @return array
	 */
	public function filter_migration_stats( $migration_stats ) {
		if ( ! is_array( $migration_stats ) ) {
			return $migration_stats;
		}

		$current_migration = StateFactory::create( 'current_migration' )->load_state( MigrationHelper::get_current_migration_id() );

		try {
			$migration_stats['last_payload_retry_count'] = $current_migration->get( 'last_payload_retry_count' );
		} catch ( Exception $exception ) {
			$migration_stats['last_payload_retry_count'] = 0;
		}

		return $migration_stats;
	}

	/**
	 * Does the destination file have a part suffix?
	 *
	 * @param string $dest
	 *
	 * @return bool
	 */
	private function has_part_suffix( $dest ) {
		return false !== strrpos( $dest, self::PART_SUFFIX, strlen( $dest ) - strlen( self::PART_SUFFIX ) );
	}

	/**
	 * Stores the payload retry attempts the state data.
	 *
	 * @param array $payload_contents
	 *
	 * @return void
	 */
	private function record_payload_retries_state( $payload_contents ) {
		$current_migration = StateFactory::create( 'current_migration' )->load_state( MigrationHelper::get_current_migration_id() );

		if ( is_a( $current_migration, CurrentMigrationState::class ) && ! empty( $payload_contents ) ) {
			try {
				$last_payload_retry_count = (int) $current_migration->get( 'last_payload_retry_count' );
				$last_payload_checksum    = $current_migration->get( 'last_payload_checksum' );

				$payload_checksum = md5( serialize( $payload_contents ) );
				if ( $last_payload_checksum === $payload_checksum ) {
					//increment the counter
					$current_migration->set( 'last_payload_retry_count', ++$last_payload_retry_count, false );
				} else {
					//Reset the counter if the checksums don't match
					$current_migration->set( 'last_payload_retry_count', 0, false );
				}

				$current_migration->set( 'last_payload_checksum', $payload_checksum, false );
				$current_migration->update_state();
			} catch ( Exception $exception ) {
				//Initialize the properties with default values
				$current_migration->set( 'last_payload_retry_count', 0, false );
				$current_migration->set( 'last_payload_checksum', '', false );
				$current_migration->update_state();
			}
		}
	}

	/**
	 * Strip the part suffix from the destination file.
	 *
	 * @param string $dest
	 *
	 * @return string
	 */
	private function trim_part_suffix( $dest ) {
		if ( ! $this->has_part_suffix( $dest ) ) {
			return $dest;
		}

		return substr( $dest, 0, -strlen( self::PART_SUFFIX ) );
	}

	/**
	 * Raises an exception if a directory exists and is not writable.
	 *
	 * @param string $dirname The directory path to check for.
	 * @param string $dest    A file path to be included in the exception's message.
	 *
	 * @return null|WP_Error
	 */
	public function check_directory_is_writable( $dirname, $dest ) {
		if ( is_dir( $dirname ) && ! is_writable( $dirname ) ) {
			if ( $this->filesystem->can_get_file_permissions() ) {
				$message = sprintf(
					__(
						'The parent folder of the file `%s` is not writable. Folder permissions are %s. Please ensure the web server can read from and write to this file\'s parent folder/directory.',
						'wp-migrate-db'
					),
					$dest,
					$this->filesystem->fileperms_as_string( $dirname )
				);
			} else {
				$message = sprintf(
					__(
						'The parent folder of the file `%s` is not writable. Please ensure the web server can read from and write to this file\'s parent folder/directory.',
						'wp-migrate-db'
					),
					$dest
				);
			}

			return new WP_Error( 'wpmdb-file_transfer-check_directory_error', $message );
		}

		return null;
	}

	/**
	 * Creates a directory. Raises an exception on failure.
	 *
	 * @param string $dirname The path of the directory to create.
	 *
	 * @return null|WP_Error
	 */
	public function create_directory( $dirname ) {
		if ( ! $this->filesystem->mkdir( $dirname ) ) {
			$msg = sprintf( __( 'Could not create directory: %s', 'wp-migrate-db' ), $dirname );

			return new WP_Error( 'wpmdb-file_transfer-create_directory_error', $msg );
		}

		return null;
	}

	/**
	 * Raises an exception if the specified file exists but is not writable.
	 *
	 * @param string $filepath The path of the file to check.
	 *
	 * @return null|WP_Error
	 */
	public function check_file_is_writable( $filepath ) {
		if ( file_exists( $filepath ) && ! wp_is_writable( $filepath ) ) {
			// If we are on Unix, get file permissions and include them in the message.
			if ( $this->filesystem->can_get_file_permissions() ) {
				$message = sprintf(
					__(
						'The `%s` file is not writable. It has permissions %s. Please ensure the web server can read from and write to this file.',
						'wp-migrate-db'
					),
					$filepath,
					$this->filesystem->fileperms_as_string( $filepath )
				);
			} else {
				$message = sprintf(
					__(
						'The `%s` file is not writable, please ensure the web server can read from and write to this file.',
						'wp-migrate-db'
					),
					$filepath
				);
			}

			return new WP_Error( 'wpmdb-file_transfer-file_not_writable_error', $message );
		}

		return null;
	}
}
