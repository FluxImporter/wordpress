<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\Repositories\FileRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FileUploadEndpoint extends BaseEndpoint
{
    private const ALLOWED_MIMES = [
        'application/json',
        'application/xml',
        'text/xml',
        'text/csv',
        'application/csv',
    ];

    private const ALLOWED_EXTS = ['json', 'xml', 'csv'];

    public function __construct(private readonly FileRepository $files)
    {
    }

    public function register(): void
    {
        $this->registerRoute('files', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $files = $request->get_file_params();
        $file = $files['file'] ?? null;
        if (! is_array($file) || ! isset($file['tmp_name'], $file['name'], $file['size'])) {
            return $this->error('file_missing', 'No file uploaded', 400);
        }

        $originalName = (string) $file['name'];
        $fileSize = (int) $file['size'];

        $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        $detected = wp_check_filetype($originalName);
        $mime = $detected['type'] ?? false;
        if (
            ! in_array($ext, self::ALLOWED_EXTS, true)
            || false === $mime
            || ! in_array((string) $mime, self::ALLOWED_MIMES, true)
        ) {
            return $this->error('invalid_type', 'Only .json / .xml / .csv files are allowed', 400);
        }

        if ($fileSize > wp_max_upload_size()) {
            return $this->error('file_too_large', 'File exceeds maximum upload size', 413);
        }

        $uploaded = wp_handle_upload($file, ['test_form' => false]);
        if (! isset($uploaded['file']) || isset($uploaded['error'])) {
            $msg = isset($uploaded['error']) ? (string) $uploaded['error'] : 'Upload failed';
            return $this->error('upload_failed', $msg, 500);
        }

        $uploadedPath = (string) $uploaded['file'];
        $sha = substr((string) hash_file('sha256', $uploadedPath), 0, 12);

        $id = $this->files->create([
            'name'     => $originalName,
            'filename' => basename($uploadedPath),
            'path'     => $uploadedPath,
            'type'     => (string) $mime,
            'size'     => $fileSize,
        ]);

        $hashedName = sprintf('%d-%s.%s', $id, $sha, $ext);
        $finalPath = dirname($uploadedPath) . '/' . $hashedName;
        if ($uploadedPath !== $finalPath) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            @rename($uploadedPath, $finalPath);
            $this->files->delete($id);
            $id = $this->files->create([
                'name'     => $originalName,
                'filename' => $hashedName,
                'path'     => $finalPath,
                'type'     => (string) $mime,
                'size'     => $fileSize,
            ]);
        }

        return $this->success($this->files->find($id), 201);
    }
}
