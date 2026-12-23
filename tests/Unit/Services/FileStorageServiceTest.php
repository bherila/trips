<?php

namespace Tests\Unit\Services;

use App\Services\FileStorageService;
use Tests\TestCase;

class FileStorageServiceTest extends TestCase
{
    /**
     * The S3 adapter returns the URL together with the headers it signed; the method used
     * to declare `: string`, so every call threw a TypeError. Presigning is computed
     * locally; no request reaches S3.
     */
    public function test_signed_upload_url_returns_the_url_and_the_signed_headers(): void
    {
        config([
            'filesystems.disks.s3.key' => 'test-key',
            'filesystems.disks.s3.secret' => 'test-secret',
            'filesystems.disks.s3.region' => 'us-east-1',
            'filesystems.disks.s3.bucket' => 'test-bucket',
        ]);

        $signed = app(FileStorageService::class)->getSignedUploadUrl('uploads/a.pdf', 'application/pdf', 5);

        $this->assertStringContainsString('uploads/a.pdf', $signed['url']);
        $this->assertStringContainsString('X-Amz-Signature=', $signed['url']);
        $this->assertArrayHasKey('Host', $signed['headers']);
    }
}
