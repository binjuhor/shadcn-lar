<?php

namespace App\Services;

use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PresignedUrlService
{
    private const IMAGE_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
    ];

    /**
     * Allowed extension => MIME type per bucket. Anything else (HTML, SVG, scripts...)
     * would be served from the public storage domain and could run in a browser.
     */
    private const ALLOWED_TYPES = [
        'uploads/images' => self::IMAGE_TYPES,
        'uploads/avatars' => self::IMAGE_TYPES,
        'uploads/attachments' => self::IMAGE_TYPES + ['pdf' => 'application/pdf'],
    ];

    private const DEFAULT_EXPIRY_MINUTES = 10;

    private const MAX_FILE_SIZE = 10485760; // 10MB

    /**
     * @param  bool  $unique  Kept for backwards compatibility; keys are now always unique.
     */
    public function generateUploadUrl(
        string $bucketId,
        string $filename,
        string $mimeType,
        int $contentLength,
        bool $unique = true,
    ): array {
        $this->validateBucketId($bucketId);
        $this->validateContentLength($contentLength);
        $this->validateFileType($bucketId, $filename, $mimeType);

        $path = $this->buildPath($bucketId, $filename);
        $client = $this->getS3Client();
        $bucket = config('filesystems.disks.r2.bucket');

        $command = $client->getCommand('PutObject', [
            'Bucket' => $bucket,
            'Key' => $path,
            'ContentType' => $mimeType,
            'ContentLength' => $contentLength,
        ]);

        $presignedRequest = $client->createPresignedRequest(
            $command,
            '+'.self::DEFAULT_EXPIRY_MINUTES.' minutes'
        );

        return [
            'path' => $path,
            'url' => (string) $presignedRequest->getUri(),
            'headers' => [
                'Content-Type' => $mimeType,
            ],
        ];
    }

    private function validateBucketId(string $bucketId): void
    {
        if (! array_key_exists($bucketId, self::ALLOWED_TYPES)) {
            throw new InvalidArgumentException(
                "Invalid bucket ID: {$bucketId}. Allowed: ".implode(', ', array_keys(self::ALLOWED_TYPES))
            );
        }
    }

    private function validateFileType(string $bucketId, string $filename, string $mimeType): void
    {
        $allowed = self::ALLOWED_TYPES[$bucketId];
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (! isset($allowed[$extension]) || $allowed[$extension] !== strtolower($mimeType)) {
            throw new InvalidArgumentException(
                'File type not allowed. Allowed extensions: '.implode(', ', array_keys($allowed)).'.'
            );
        }
    }

    private function validateContentLength(int $contentLength): void
    {
        if ($contentLength <= 0 || $contentLength > self::MAX_FILE_SIZE) {
            throw new InvalidArgumentException(
                'Content length must be between 1 and '.self::MAX_FILE_SIZE.' bytes.'
            );
        }
    }

    /**
     * Keys always start with a UUID: a predictable key would let one user overwrite
     * another user's file that happens to share a name in the same month.
     */
    private function buildPath(string $bucketId, string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $slug = Str::slug(pathinfo($filename, PATHINFO_FILENAME));
        $date = now();

        $name = Str::uuid().($slug !== '' ? "_{$slug}" : '');

        return "{$bucketId}/{$date->format('Y')}/{$date->format('m')}/{$name}.{$extension}";
    }

    private function getS3Client(): S3Client
    {
        /** @var AwsS3V3Adapter $disk */
        $disk = Storage::disk('r2');

        return $disk->getClient();
    }
}
