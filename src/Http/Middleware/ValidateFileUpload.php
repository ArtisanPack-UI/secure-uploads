<?php

/**
 * ValidateFileUpload route middleware.
 *
 * @package    ArtisanPack_UI
 * @subpackage SecureUploads
 *
 * @author     Jacob Martella <support@artisanpackui.dev>
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\SecureUploads\Http\Middleware;

use ArtisanPackUI\SecureUploads\Contracts\FileValidatorInterface;
use ArtisanPackUI\SecureUploads\Events\FileUploadRejected;
use ArtisanPackUI\SecureUploads\FileUpload\RequestContext;
use ArtisanPackUI\SecureUploads\Services\FileUploadRateLimiter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

class ValidateFileUpload
{
    /**
     * Create a new middleware instance.
     */
    public function __construct(
        protected FileValidatorInterface $validator,
        protected FileUploadRateLimiter $rateLimiter,
    ) {
    }

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     * @param  string  ...$allowedTypes  Optional MIME type patterns to allow
     */
    public function handle( Request $request, Closure $next, ...$allowedTypes ): Response
    {
        // Skip if file upload security is disabled
        if ( ! config( 'artisanpack.secure-uploads.enabled', true ) ) {
            return $next( $request );
        }

        // Check rate limiting
        if ( config( 'artisanpack.secure-uploads.rateLimiting.enabled', true ) ) {
            $totalSize = $this->calculateTotalUploadSize( $request );

            if ( ! $this->rateLimiter->attempt( $request, $totalSize ) ) {
                return $this->rateLimitResponse( $request );
            }
        }

        // Get all uploaded files from the request
        $files = $this->getAllUploadedFiles( $request );

        if ( empty( $files ) ) {
            return $next( $request );
        }

        // Validate each file
        $errors = [];

        foreach ( $files as $key => $file ) {
            if ( $file instanceof UploadedFile ) {
                $result = $this->validator->validate( $file, [
                    'allowedMimeTypes' => ! empty( $allowedTypes ) ? $allowedTypes : null,
                ] );

                if ( $result->failed() ) {
                    $errors[ $key ] = $result->getErrors();

                    // Dispatch rejection event
                    event( new FileUploadRejected(
                        $file->getClientOriginalName(),
                        $result->getErrors(),
                        $request->user(),
                        RequestContext::fromRequest( $request ),
                    ) );
                }
            }
        }

        if ( ! empty( $errors ) ) {
            return $this->validationErrorResponse( $request, $errors );
        }

        // Attach validation results to request for downstream use
        $request->attributes->set( 'file_validation_passed', true );

        return $next( $request );
    }

    /**
     * Get all uploaded files from the request, flattened to dot-notated keys.
     *
     * Recurses into nested arrays (e.g. `files[images][avatars][0]`) so that
     * a deeply nested field can't skip validation.
     *
     * @return array<string, UploadedFile>
     */
    protected function getAllUploadedFiles( Request $request ): array
    {
        $files = [];
        $this->flattenUploadedFiles( $request->allFiles(), '', $files );

        return $files;
    }

    /**
     * Collect every uploaded file in a nested array, keyed by its path.
     *
     * @since 1.0.2
     *
     * @param  array<int|string, mixed>     $input
     * @param  array<string, UploadedFile>  $out
     */
    protected function flattenUploadedFiles( array $input, string $prefix, array &$out ): void
    {
        foreach ( $input as $key => $value ) {
            $path = '' === $prefix ? (string) $key : "{$prefix}.{$key}";

            if ( $value instanceof UploadedFile ) {
                // `files[a.b]` and `files[a][b]` have the same path.
                while ( isset( $out[ $path ] ) ) {
                    $path .= '*';
                }

                $out[ $path ] = $value;
            } elseif ( is_array( $value ) ) {
                $this->flattenUploadedFiles( $value, $path, $out );
            }
        }
    }

    /**
     * Calculate total size of all uploads.
     */
    protected function calculateTotalUploadSize( Request $request ): int
    {
        $totalSize = 0;

        foreach ( $this->getAllUploadedFiles( $request ) as $file ) {
            $totalSize += $file->getSize() ?: 0;
        }

        return $totalSize;
    }

    /**
     * Return rate limit exceeded response.
     */
    protected function rateLimitResponse( Request $request ): Response
    {
        $retryAfter = $this->rateLimiter->availableIn( $request );

        if ( $request->expectsJson() ) {
            return response()->json( [
                'message'     => 'Too many upload attempts. Please try again later.',
                'retry_after' => $retryAfter,
            ], 429 )->header( 'Retry-After', $retryAfter );
        }

        return response( 'Too many upload attempts. Please try again later.', 429 )
            ->header( 'Retry-After', $retryAfter );
    }

    /**
     * Return validation error response.
     */
    protected function validationErrorResponse( Request $request, array $errors ): Response
    {
        if ( $request->expectsJson() ) {
            return response()->json( [
                'message' => 'File validation failed.',
                'errors'  => $errors,
            ], 422 );
        }

        return redirect()
            ->back()
            ->withInput()
            ->withErrors( $errors, 'file_upload' );
    }
}
