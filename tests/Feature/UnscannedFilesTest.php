<?php

declare( strict_types=1 );

use ArtisanPackUI\SecureUploads\Contracts\MalwareScannerInterface;
use ArtisanPackUI\SecureUploads\Contracts\SecureFileStorageInterface;
use ArtisanPackUI\SecureUploads\Events\FileUploadRejected;
use ArtisanPackUI\SecureUploads\Events\MalwareDetected;
use ArtisanPackUI\SecureUploads\FileUpload\ScanResult;
use ArtisanPackUI\SecureUploads\Http\Middleware\ScanUploadedFiles;
use ArtisanPackUI\SecureUploads\Http\Middleware\ValidateFileUpload;
use ArtisanPackUI\SecureUploads\Models\SecureUploadedFile;
use ArtisanPackUI\SecureUploads\Services\Scanners\ClamAvScanner;
use ArtisanPackUI\SecureUploads\Services\Scanners\VirusTotalScanner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter;

uses( RefreshDatabase::class );

/**
 * A scanner that gives the results it is told to, in order. The last one repeats.
 */
function fakeScanner( ScanResult|Throwable ...$results ): object
{
    $scanner = new class( $results ) implements MalwareScannerInterface {
        public array $scanned = [];

        public function __construct( private array $results )
        {
        }

        public function scan( string $filePath ): ScanResult
        {
            $this->scanned[] = file_get_contents( $filePath );
            $result          = count( $this->results ) > 1 ? array_shift( $this->results ) : $this->results[0];

            if ( $result instanceof Throwable ) {
                throw $result;
            }

            return $result;
        }

        public function isAvailable(): bool
        {
            return true;
        }

        public function getName(): string
        {
            return 'fake';
        }
    };

    config( ['artisanpack.secure-uploads.malwareScanning.enabled' => true] );
    app()->instance( MalwareScannerInterface::class, $scanner );
    app()->forgetInstance( SecureFileStorageInterface::class );

    return $scanner;
}

function storedRow( array $attributes = [] ): SecureUploadedFile
{
    $name = $attributes['original_name'] ?? uniqid() . '.txt';
    Storage::disk( $attributes['disk'] ?? 'local' )->put( $name, 'contents of ' . $name );

    $times = array_intersect_key( $attributes, ['created_at' => 1] );

    $file = SecureUploadedFile::create( array_merge( [
        'original_name' => $name,
        'storage_path'  => $name,
        'disk'          => 'local',
        'mime_type'     => 'text/plain',
        'size'          => strlen( 'contents of ' . $name ),
        'hash'          => hash( 'sha256', $name ),
        'scan_status'   => ScanResult::STATUS_PENDING,
    ], $attributes ) );

    if ( [] !== $times ) {
        $file->forceFill( $times )->save();
    }

    return $file->refresh();
}

/**
 * An executable that answers like clamscan.
 */
function fakeClamscan( string $stdout, string $stderr, int $code ): ClamAvScanner
{
    $path = tempnam( sys_get_temp_dir(), 'clamscan-' );
    file_put_contents( $path, "#!/bin/sh\necho " . escapeshellarg( $stdout ) . "\n"
        . ( '' === $stderr ? '' : 'echo ' . escapeshellarg( $stderr ) . " >&2\n" ) . "exit {$code}\n" );
    chmod( $path, 0755 );
    register_shutdown_function( static fn () => @unlink( $path ) );

    return new ClamAvScanner( '/nonexistent.sock', $path, 10 );
}

beforeEach( function (): void {
    if ( ! Schema::hasTable( 'users' ) ) {
        Schema::create( 'users', fn ( Blueprint $table ) => $table->id() );
    }

    Storage::fake( 'local' );
    Storage::fake( 'cloud' );
} );

describe( 'signed links', function (): void {
    it( 'refuses files that nobody has cleared', function ( string $status, array $metadata, int $expected ): void {
        fakeScanner( ScanResult::clean() );
        $file = storedRow( ['scan_status' => $status, 'metadata' => $metadata] );

        $this->get( $file->getSecureUrl() )->assertStatus( $expected );
        $this->get( $file->getDownloadUrl() )->assertStatus( $expected );
    } )->with( [
        'pending'     => ['pending', [], 423],
        'error'       => ['error', [], 423],
        'infected'    => ['infected', [], 451],
        'quarantined' => ['clean', ['quarantined_at' => '2026-12-31'], 423],
    ] );

    it( 'serves a cleared file, and tells browsers not to guess its type', function (): void {
        fakeScanner( ScanResult::clean() );

        $this->get( storedRow( ['scan_status' => 'clean'] )->getSecureUrl() )
            ->assertOk()
            ->assertHeader( 'X-Content-Type-Options', 'nosniff' );
    } );

    it( 'keeps serving unscanned files on sites that do not scan, but never infected ones', function (): void {
        $this->get( storedRow()->getSecureUrl() )->assertOk();
        $this->get( storedRow( ['scan_status' => 'infected'] )->getSecureUrl() )->assertStatus( 451 );
    } );

    it( 'serves files whose scan failed when the site lets those through', function (): void {
        fakeScanner( ScanResult::clean() );
        config( ['artisanpack.secure-uploads.malwareScanning.failOnScanError' => false] );

        $this->get( storedRow( ['scan_status' => 'error'] )->getSecureUrl() )->assertOk();
        $this->get( storedRow()->getSecureUrl() )->assertStatus( 423 );
    } );
} );

describe( 'storing', function (): void {
    it( 'refuses a file that could not be scanned', function ( ScanResult|Throwable $result ): void {
        fakeScanner( $result );

        expect( fn () => app( SecureFileStorageInterface::class )->store( UploadedFile::fake()->image( 'a.jpg' ) ) )
            ->toThrow( RuntimeException::class, 'could not be scanned' );

        expect( SecureUploadedFile::count() )->toBe( 0 )
            ->and( Storage::disk( 'local' )->allFiles() )->toBe( [] );
    } )->with( [
        'error'     => [fn () => ScanResult::error( 'down' )],
        'exception' => [fn () => new LogicException( 'down' )],
    ] );

    it( 'stores it with an error status when the site lets those through', function (): void {
        fakeScanner( ScanResult::error( 'down' ) );
        config( ['artisanpack.secure-uploads.malwareScanning.failOnScanError' => false] );

        app( SecureFileStorageInterface::class )->store( UploadedFile::fake()->image( 'a.jpg' ) );

        expect( SecureUploadedFile::sole()->scan_status )->toBe( 'error' );
    } );

    it( 'writes nothing when a file is infected', function (): void {
        Event::fake( [MalwareDetected::class] );
        fakeScanner( ScanResult::infected( 'Test.Virus' ) );

        expect( fn () => app( SecureFileStorageInterface::class )->store( UploadedFile::fake()->image( 'a.jpg' ) ) )
            ->toThrow( RuntimeException::class, 'Malware detected: Test.Virus' );

        expect( SecureUploadedFile::count() )->toBe( 0 )
            ->and( Storage::disk( 'local' )->allFiles() )->toBe( [] );
        Event::assertDispatched( MalwareDetected::class );
    } );

    it( 'does not call a file clean when there is no scanner', function (): void {
        config( ['artisanpack.secure-uploads.malwareScanning.enabled' => true] );

        app( SecureFileStorageInterface::class )->store( UploadedFile::fake()->image( 'a.jpg' ) );

        $file = SecureUploadedFile::sole();
        expect( $file->scan_status )->toBe( 'pending' )->and( $file->scanned_at )->toBeNull();
        $this->artisan( 'security:scan-quarantine' )->assertFailed();
        expect( $file->refresh()->scan_status )->toBe( 'pending' );
    } );
} );

describe( 'middleware', function (): void {
    it( 'validates files at any depth', function (): void {
        Route::post( '/deep', fn () => 'ok' )->middleware( 'validate.upload' );
        $php = UploadedFile::fake()->createWithContent( 'x.php', '<?php echo 1;' );

        $this->post( '/deep', ['a' => ['b' => ['c' => $php]]], ['Accept' => 'application/json'] )
            ->assertStatus( 422 )
            ->assertJsonStructure( ['errors' => ['a.b.c']] );
    } );

    it( 'only marks a request as passed when a scanner looked at it', function ( ?ScanResult $result, bool $passed ): void {
        config( [
            'artisanpack.secure-uploads.malwareScanning.enabled'         => true,
            'artisanpack.secure-uploads.malwareScanning.failOnScanError' => false,
        ] );

        if ( null !== $result ) {
            fakeScanner( $result );
        }

        Route::post( '/scan', fn () => var_export( request()->attributes->get( 'malware_scan_passed', false ), true ) )
            ->middleware( 'scan.upload' );

        $this->post( '/scan', ['f' => UploadedFile::fake()->image( 'a.jpg' )] )
            ->assertOk()
            ->assertSee( var_export( $passed, true ) );
    } )->with( [
        'clean'      => [fn () => ScanResult::clean(), true],
        'pending'    => [fn () => ScanResult::pending(), false],
        'error'      => [fn () => ScanResult::error( 'x' ), false],
        'no scanner' => [null, false],
    ] );

    it( 'refuses an unfinished scan when the site is strict', function (): void {
        fakeScanner( ScanResult::pending() );
        Route::post( '/scan', fn () => 'ok' )->middleware( 'scan.upload' );

        $this->post( '/scan', ['f' => UploadedFile::fake()->image( 'a.jpg' )], ['Accept' => 'application/json'] )
            ->assertStatus( 422 );
    } );
} );

describe( 'clamscan', function (): void {
    it( 'reads the result', function ( string $stdout, string $stderr, int $code, string $status, ?string $threat ): void {
        $result = fakeClamscan( $stdout, $stderr, $code )->scan( __FILE__ );

        expect( $result->status )->toBe( $status )->and( $result->threatName )->toBe( $threat );
    } )->with( [
        'clean'                     => ['/tmp/a: OK', '', 0, 'clean', null],
        'clean with a warning'      => ['/tmp/a: OK', 'LibClamAV Warning: old', 0, 'clean', null],
        'find'                      => ['/tmp/a: Eicar-Test FOUND', '', 1, 'infected', 'Eicar-Test'],
        'find with a warning'       => ['/tmp/a: Eicar-Test FOUND', 'LibClamAV Warning: old', 1, 'infected', 'Eicar-Test'],
        'find in a misleading path' => ['/tmp/x: OK/a: Eicar-Test FOUND', '', 1, 'infected', 'Eicar-Test'],
        'find without a name'       => ['', '', 1, 'infected', 'Unknown threat'],
        'failure that prints OK'    => ['/tmp/a: OK', 'ERROR: database', 2, 'error', null],
    ] );
} );

describe( 'clamd', function (): void {
    it( 'sends the contents when the daemon can\'t open the file', function ( string $contents, int $limit, string $status, ?string $threat ): void {
        $socket = sys_get_temp_dir() . '/clamd-' . bin2hex( random_bytes( 4 ) );
        $script = tempnam( sys_get_temp_dir(), 'clamd-' );
        $file   = tempnam( sys_get_temp_dir(), 'upload-' );
        file_put_contents( $file, $contents );
        file_put_contents( $script, <<<'PHP'
            <?php
            [ , $path, $limit ] = $argv;
            $server = stream_socket_server( 'unix://' . $path );
            fwrite( STDOUT, "ready\n" );

            for ( $i = 0; $i < 2; $i++ ) {
                $client  = stream_socket_accept( $server, 10 );
                $command = rtrim( fgets( $client ) );

                if ( 'nINSTREAM' !== $command ) {
                    fwrite( $client, substr( $command, 5 ) . ": Access denied. ERROR\n" );
                    fclose( $client );
                    continue;
                }

                $data = '';
                while ( 0 < ( $size = unpack( 'N', stream_get_contents( $client, 4 ) )[1] ) ) {
                    $data .= stream_get_contents( $client, $size );
                    if ( strlen( $data ) > $limit ) {
                        fwrite( $client, "INSTREAM size limit exceeded. ERROR\n" );
                        fclose( $client );
                        exit;
                    }
                }
                fwrite( $client, str_ends_with( $data, 'EICAR' ) ? "stream: Eicar-Test FOUND\n" : "stream: OK\n" );
                fclose( $client );
            }
            PHP );

        $daemon = proc_open( [ PHP_BINARY, $script, $socket, (string) $limit ], [ 1 => [ 'pipe', 'w' ] ], $pipes );
        fgets( $pipes[1] );

        try {
            $result = ( new ClamAvScanner( $socket, '/nonexistent', 10 ) )->scan( $file );
        } finally {
            proc_terminate( $daemon );
            proc_close( $daemon );
            array_map( 'unlink', array_filter( [ $socket, $script, $file ], 'file_exists' ) );
        }

        expect( $result->status )->toBe( $status )->and( $result->threatName )->toBe( $threat );
    } )->with( [
        'nothing found'       => [ 'hello', 1_000_000, 'clean', null ],
        'an empty file'       => [ '', 1_000_000, 'clean', null ],
        'a find at the end'   => [ str_repeat( 'a', 300_000 ) . 'EICAR', 1_000_000, 'infected', 'Eicar-Test' ],
        'over the size limit' => [ str_repeat( 'a', 3_000_000 ), 100_000, 'error', null ],
    ] );
} );

it( 'checks both files when two field names have the same path', function (): void {
    Event::fake( [ FileUploadRejected::class ] );

    $request = Request::create( '/x', 'POST', [], [], [ 'files' => [
        'a.b' => UploadedFile::fake()->createWithContent( 'one.php', '<?php echo 1;' ),
        'a'   => [ 'b' => UploadedFile::fake()->createWithContent( 'two.php', '<?php echo 2;' ) ],
    ] ], [ 'HTTP_ACCEPT' => 'application/json' ] );

    $response = app( ValidateFileUpload::class )->handle( $request, fn () => response( 'ok' ) );

    expect( $response->getStatusCode() )->toBe( 422 )
        ->and( json_decode( $response->getContent(), true )['errors'] )->toHaveCount( 2 );
    Event::assertDispatchedTimes( FileUploadRejected::class, 2 );
} );

it( 'scans both files when two field names have the same path', function ( string $infected ): void {
    config( ['artisanpack.secure-uploads.malwareScanning.enabled' => true] );

    $dotted = UploadedFile::fake()->createWithContent( 'one.txt', 'one' );
    $nested = UploadedFile::fake()->createWithContent( 'two.txt', 'two' );

    $scanner = Mockery::mock( MalwareScannerInterface::class );
    $scanner->shouldReceive( 'isAvailable' )->andReturn( true );
    $scanner->shouldReceive( 'getName' )->andReturn( 'fake' );
    $scanner->shouldReceive( 'scan' )->andReturnUsing(
        fn ( string $path ) => $infected === file_get_contents( $path ) ? ScanResult::infected( 'Eicar' ) : ScanResult::clean(),
    );

    $request = Request::create( '/x', 'POST', [], [], ['files' => [
        'a.b' => $dotted,
        'a'   => ['b' => $nested],
    ]], ['HTTP_ACCEPT' => 'application/json'] );

    $response = ( new ScanUploadedFiles( $scanner ) )->handle( $request, fn () => response( 'ok' ) );

    expect( $response->getStatusCode() )->toBe( 422 );
} )->with( ['one', 'two'] );

describe( 'VirusTotal', function (): void {
    beforeEach( function (): void {
        config( ['artisanpack.secure-uploads.malwareScanning.virustotal' => ['apiKey' => 'k', 'timeout' => 5, 'detectionThreshold' => 3]] );
        Cache::flush();
    } );

    it( 'does not call a file clean before an engine has answered', function ( array $attributes ): void {
        Http::fake( ['*' => Http::response( ['data' => ['attributes' => $attributes]] )] );

        expect( ( new VirusTotalScanner() )->scan( __FILE__ )->status )->toBe( 'pending' );
    } )->with( [
        'no stats'   => [[]],
        'zero stats' => [['last_analysis_stats' => ['malicious' => 0, 'suspicious' => 0, 'undetected' => 0]]],
    ] );

    it( 'asks again after an error, but remembers a verdict', function (): void {
        $clean = ['data' => ['attributes' => ['last_analysis_stats' => ['undetected' => 60]]]];
        Http::fakeSequence()->push( [], 429 )->push( $clean );
        $scanner = new VirusTotalScanner();

        expect( $scanner->scan( __FILE__ )->status )->toBe( 'error' )
            ->and( $scanner->scan( __FILE__ )->status )->toBe( 'clean' )
            ->and( $scanner->scan( __FILE__ )->status )->toBe( 'clean' );
        Http::assertSentCount( 2 );
    } );

    it( 'does not use a verdict that an earlier version cached', function (): void {
        Cache::put( 'virustotal_scan_' . hash_file( 'sha256', __FILE__ ), ScanResult::clean( 'virustotal' )->toArray() );
        Http::fake( ['*' => Http::response( ['data' => ['attributes' => []]] )] );

        expect( ( new VirusTotalScanner() )->scan( __FILE__ )->status )->toBe( 'pending' );
    } );

    it( 'uses the threshold from the config', function (): void {
        Http::fake( ['*' => Http::response( ['data' => ['attributes' => ['last_analysis_stats' => ['malicious' => 2, 'undetected' => 60]]]] )] );

        expect( ( new VirusTotalScanner() )->scan( __FILE__ )->status )->toBe( 'clean' );
    } );
} );

describe( 'security:scan-quarantine', function (): void {
    it( 'does not let failing files hold up new ones', function (): void {
        fakeScanner( ScanResult::clean() );
        $failing = storedRow( ['scan_status' => 'error', 'scanned_at' => now()->subHour(), 'created_at' => now()->subDay()] );
        $new     = storedRow();

        $this->artisan( 'security:scan-quarantine', ['--limit' => 1] )->assertSuccessful();

        expect( $new->refresh()->scan_status )->toBe( 'clean' )
            ->and( $failing->refresh()->scan_status )->toBe( 'error' );
    } );

    it( 'keeps an unfinished scan pending and moves on', function (): void {
        fakeScanner( ScanResult::pending(), ScanResult::clean() );
        [$first, $second] = [storedRow( ['created_at' => now()->subDay()] ), storedRow()];

        $this->artisan( 'security:scan-quarantine', ['--limit' => 1] )->assertSuccessful();
        $this->artisan( 'security:scan-quarantine', ['--limit' => 1] )->assertSuccessful();

        expect( $first->refresh()->scan_status )->toBe( 'pending' )
            ->and( $second->refresh()->scan_status )->toBe( 'clean' );
    } );

    it( 'carries on when the scanner throws', function (): void {
        fakeScanner( new LogicException( 'broken' ) );
        $file = storedRow();

        $this->artisan( 'security:scan-quarantine' )->assertSuccessful();

        expect( $file->refresh()->scan_status )->toBe( 'error' );
    } );

    it( 'scans files that are not on a local path', function (): void {
        $scanner = fakeScanner( ScanResult::clean() );
        $file    = storedRow( ['disk' => 'cloud', 'original_name' => 'remote.txt'] );
        $disk    = Mockery::mock( Storage::disk( 'cloud' ) )->makePartial();
        $disk->shouldReceive( 'path' )->andReturn( __FILE__ );
        $disk->shouldReceive( 'getAdapter' )->andReturn( Mockery::mock( FilesystemAdapter::class ) );
        Storage::set( 'cloud', $disk );

        $this->artisan( 'security:scan-quarantine' )->assertSuccessful();

        expect( $scanner->scanned )->toBe( ['contents of remote.txt'] )
            ->and( $file->refresh()->scan_status )->toBe( 'clean' );
    } );
} );

describe( 'security:cleanup-files', function (): void {
    beforeEach( function (): void {
        $old = ['created_at' => now()->subDays( 60 )];

        storedRow( $old + ['original_name' => 'loose.txt'] );
        storedRow( $old + ['original_name' => 'attached.txt', 'fileable_type' => 'Post', 'fileable_id' => 1] );
        storedRow( $old + ['original_name' => 'infected.txt', 'scan_status' => 'infected'] );
        storedRow( $old + ['original_name' => 'held.txt', 'metadata' => ['quarantined_at' => '2026-10-01']] );
        storedRow( ['original_name' => 'new.txt'] );
    } );

    it( 'leaves the right files', function ( array $options, array $left ): void {
        $this->artisan( 'security:cleanup-files', $options )
            ->expectsConfirmation( 'Are you sure you want to delete ' . ( 5 - count( $left ) ) . ' file(s)?', 'yes' )
            ->assertSuccessful();

        expect( SecureUploadedFile::orderBy( 'id' )->pluck( 'original_name' )->all() )->toBe( $left )
            ->and( collect( Storage::disk( 'local' )->allFiles() )->sort()->values()->all() )->toBe( collect( $left )->sort()->values()->all() );
    } )->with( [
        'by default'       => [[], ['attached.txt', 'infected.txt', 'held.txt', 'new.txt']],
        'attached as well' => [['--include-attached' => true], ['infected.txt', 'held.txt', 'new.txt']],
        'only infected'    => [['--only-infected' => true], ['loose.txt', 'attached.txt', 'held.txt', 'new.txt']],
    ] );
} );
