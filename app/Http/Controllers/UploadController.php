<?php

namespace App\Http\Controllers;

use App\Services\PresignedUrlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class UploadController extends Controller
{
    public function __construct(
        private PresignedUrlService $presignedUrlService,
    ) {}

    public function generatePresignedUrl(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'bucketId' => ['required', 'string'],
            'filename' => ['required', 'string', 'max:255'],
            'mimeType' => ['required', 'string'],
            'contentLength' => ['required', 'integer', 'min:1', 'max:10485760'],
            'unique' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->presignedUrlService->generateUploadUrl(
                bucketId: $validated['bucketId'],
                filename: $validated['filename'],
                mimeType: $validated['mimeType'],
                contentLength: $validated['contentLength'],
                unique: $validated['unique'] ?? true,
            );
        } catch (InvalidArgumentException $e) {
            // Bad bucket, size or file type: a client error, not a 500.
            throw ValidationException::withMessages(['filename' => $e->getMessage()]);
        }

        return response()->json($result);
    }
}
