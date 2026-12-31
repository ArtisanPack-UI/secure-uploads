<?php

/**
 * Decides what a scan status means for a file.
 *
 * @package    ArtisanPack_UI
 * @subpackage SecureUploads
 *
 * @since      1.0.2
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SecureUploads\FileUpload;

use ArtisanPackUI\SecureUploads\Contracts\MalwareScannerInterface;
use ArtisanPackUI\SecureUploads\Models\SecureUploadedFile;
use ArtisanPackUI\SecureUploads\Services\Scanners\NullScanner;

/**
 * Decides what a scan status means for a file.
 *
 * @internal
 *
 * @since 1.0.2
 */
final class ScanPolicy
{
    /**
     * Whether files are really being scanned.
     *
     * The null scanner looks at nothing, so scanning that is switched on
     * without a real scanner doesn't count.
     *
     * @since 1.0.2
     */
    public static function isScanning( ?MalwareScannerInterface $scanner ): bool
    {
        return null !== $scanner
            && ! ( $scanner instanceof NullScanner )
            && (bool) config( 'artisanpack.secure-uploads.malwareScanning.enabled', false );
    }

    /**
     * Whether a file has to be refused when it couldn't be scanned.
     *
     * @since 1.0.2
     */
    public static function failsOnScanError(): bool
    {
        return (bool) config( 'artisanpack.secure-uploads.malwareScanning.failOnScanError', true );
    }

    /**
     * The HTTP status to refuse a file with, or null when it may be served.
     *
     * @since 1.0.2
     */
    public static function refusalStatus( SecureUploadedFile $file, ?MalwareScannerInterface $scanner ): ?int
    {
        if ( ScanResult::STATUS_INFECTED === $file->scan_status ) {
            return 451;
        }

        if ( isset( $file->metadata['quarantined_at'] ) ) {
            return 423;
        }

        if ( ScanResult::STATUS_CLEAN === $file->scan_status || ! self::isScanning( $scanner ) ) {
            return null;
        }

        if ( ScanResult::STATUS_ERROR === $file->scan_status && ! self::failsOnScanError() ) {
            return null;
        }

        return 423;
    }
}
