<?php

/**
 * `security:scan-quarantine` Artisan command.
 *
 * @package    ArtisanPack_UI
 * @subpackage SecureUploads
 *
 * @author     Jacob Martella <support@artisanpackui.dev>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SecureUploads\Console\Commands;

use ArtisanPackUI\SecureUploads\Contracts\MalwareScannerInterface;
use ArtisanPackUI\SecureUploads\Events\MalwareDetected;
use ArtisanPackUI\SecureUploads\FileUpload\RequestContext;
use ArtisanPackUI\SecureUploads\FileUpload\ScanResult;
use ArtisanPackUI\SecureUploads\Models\SecureUploadedFile;
use ArtisanPackUI\SecureUploads\Services\Scanners\NullScanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

class ScanQuarantinedFiles extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'security:scan-quarantine
                            {--limit=100 : Maximum number of files to scan}
                            {--delete-infected : Automatically delete infected files}';

    /**
     * The console command description.
     */
    protected $description = 'Scan quarantined/pending files for malware';

    /**
     * Execute the console command.
     */
    public function handle( MalwareScannerInterface $scanner ): int
    {
        if ( $scanner instanceof NullScanner ) {
            $this->error( 'No malware scanner is configured, so no file was scanned.' );

            return self::FAILURE;
        }

        if ( ! $scanner->isAvailable() ) {
            $this->error( 'Malware scanner is not available.' );

            return self::FAILURE;
        }

        $limit          = (int) $this->option( 'limit' );
        $deleteInfected = $this->option( 'delete-infected' );

        if ( $limit <= 0 ) {
            $this->error( "Invalid --limit: must be a positive integer; got '{$this->option( 'limit' )}'." );

            return self::FAILURE;
        }

        $this->info( "Scanning up to {$limit} pending files using {$scanner->getName()}..." );

        $files = SecureUploadedFile::where( function ( $query ): void {
            $query->pendingScan()
                ->orWhere( 'scan_status', ScanResult::STATUS_ERROR );
        } )
            // Never tried first, then the longest ago, so that files which
            // keep failing don't hold up the rest.
            ->orderByRaw( 'case when scanned_at is null then 0 else 1 end' )
            ->orderBy( 'scanned_at', 'asc' )
            ->orderBy( 'created_at', 'asc' )
            ->limit( $limit )
            ->get();

        if ( $files->isEmpty() ) {
            $this->info( 'No files pending scan.' );

            return self::SUCCESS;
        }

        $this->output->progressStart( $files->count() );

        $stats = [
            'clean'    => 0,
            'infected' => 0,
            'pending'  => 0,
            'error'    => 0,
        ];

        foreach ( $files as $file ) {
            if ( ! $file->existsInStorage() ) {
                $file->forceDelete();
                $this->output->progressAdvance();

                continue;
            }

            $result = $this->scan( $scanner, $file );

            if ( $result->isClean() ) {
                $file->markAsClean();
                $stats['clean']++;
            } elseif ( $result->isInfected() ) {
                $file->markAsInfected( $result->threatName ?? 'Unknown' );
                $stats['infected']++;

                // Dispatch event (use empty context for CLI)
                event( new MalwareDetected(
                    $file->original_name,
                    $result,
                    null,
                    RequestContext::empty(),
                ) );

                if ( $deleteInfected ) {
                    $file->deleteFromStorage();
                    $file->forceDelete();
                }
            } elseif ( $result->isPending() ) {
                $file->update( ['scan_status' => ScanResult::STATUS_PENDING, 'scanned_at' => now()] );
                $stats['pending']++;
            } else {
                $file->markScanError();
                $stats['error']++;
            }

            $this->output->progressAdvance();
        }

        $this->output->progressFinish();

        $this->newLine();
        $this->table(
            ['Status', 'Count'],
            [
                ['Clean', $stats['clean']],
                ['Infected', $stats['infected']],
                ['Pending', $stats['pending']],
                ['Error', $stats['error']],
            ],
        );

        if ( $stats['infected'] > 0 ) {
            $this->warn( "{$stats['infected']} infected file(s) detected!" );

            if ( $deleteInfected ) {
                $this->info( 'Infected files have been deleted.' );
            } else {
                $this->info( 'Run with --delete-infected to automatically remove infected files.' );
            }
        }

        return self::SUCCESS;
    }

    /**
     * Scan a stored file, through a temporary copy when its disk isn't local.
     *
     * @since 1.0.2
     */
    protected function scan( MalwareScannerInterface $scanner, SecureUploadedFile $file ): ScanResult
    {
        $copy = null;

        try {
            $disk = Storage::disk( $file->disk );
            $path = $file->getFullPath();

            // Elsewhere the path is only a key, which could match some other local file.
            if ( ! ( $disk->getAdapter() instanceof LocalFilesystemAdapter ) ) {
                $path = $copy = (string) tempnam( sys_get_temp_dir(), 'secure-upload-' );
                $from = $disk->readStream( $file->storage_path );

                if ( ! is_resource( $from ) || false === file_put_contents( $copy, $from ) ) {
                    return ScanResult::error( 'Unable to read file', $scanner->getName() );
                }
            }

            return $scanner->scan( $path );
        } catch ( Throwable $e ) {
            report( $e );

            return ScanResult::error( $e->getMessage(), $scanner->getName() );
        } finally {
            if ( null !== $copy ) {
                @unlink( $copy );
            }
        }
    }
}
