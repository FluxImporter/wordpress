<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Storage\PrivateFolder;
use FluxImporter\Storage\Repositories\FileRepository;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class FileUploadEndpoint extends BaseEndpoint
{
    /** The plugin's folder (`PrivateFolder`) the uploaded source files go in. */
    public const FOLDER = 'uploads';

    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const ALLOWED_MIMES = [
        'application/json',
        'application/x-ndjson',
        'application/xml',
        'text/xml',
        'text/csv',
        'application/csv',
        self::XLSX_MIME,
    ];

    /** The formats the readers take (Task 15): CSV, JSON, JSON Lines, XML and XLSX workbooks. */
    private const ALLOWED_EXTS = ['json', 'jsonl', 'ndjson', 'xml', 'csv', 'xlsx'];

    /** Extension => mime we register for the duration of an import upload. */
    private const IMPORT_MIMES = [
        'json'   => 'application/json',
        'jsonl'  => 'application/x-ndjson',
        'ndjson' => 'application/x-ndjson',
        'xml'    => 'text/xml',
        'csv'    => 'text/csv',
        'xlsx'   => self::XLSX_MIME,
    ];

    /**
     * Sniffed types we accept for those extensions. finfo reports a short XML document
     * as text/plain and a CSV as text/plain too, so plain text has to be allowed; an
     * image or executable renamed to .json still gets turned away.
     */
    private const TRUSTED_REAL_MIMES = [
        'application/json',
        'application/xml',
        'text/xml',
        'text/csv',
        'text/plain',
        'text/html',
    ];

    /** What finfo calls a workbook: its own type, or the zip it is. Only `.xlsx` takes these. */
    private const TRUSTED_XLSX_MIMES = [self::XLSX_MIME, 'application/zip', 'application/octet-stream'];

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

        $release = $this->allowImportMimes();
        try {
            return $this->store($file);
        } finally {
            $release();
        }
    }

    /**
     * WordPress allows neither .json, .jsonl nor .xml uploads out of the box — get_allowed_mime_types()
     * carries csv and nothing else this plugin needs — and wp_check_filetype_and_ext() makes a
     * final pass against that same list, so widening it is the only thing that works. Both
     * filters are registered for the length of one upload and removed again, leaving the rest
     * of the media library on core's rules.
     *
     * @return callable(): void Removes the filters again.
     */
    private function allowImportMimes(): callable
    {
        $addMimes = static fn (array $allowed): array => array_merge($allowed, self::IMPORT_MIMES);

        $trustExtension = static function (
            array $checked,
            string $file,
            string $filename,
            ?array $mimes = null,
            string|false|null $realMime = null
        ): array {
            $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
            if (! isset(self::IMPORT_MIMES[$ext])) {
                return $checked;
            }
            $trusted = 'xlsx' === $ext ? self::TRUSTED_XLSX_MIMES : self::TRUSTED_REAL_MIMES;
            if (is_string($realMime) && ! in_array($realMime, $trusted, true)) {
                return $checked;
            }

            return [
                'ext'             => $ext,
                'type'            => self::IMPORT_MIMES[$ext],
                'proper_filename' => $checked['proper_filename'] ?? false,
            ];
        };

        add_filter('upload_mimes', $addMimes);
        add_filter('wp_check_filetype_and_ext', $trustExtension, 10, 5);

        return static function () use ($addMimes, $trustExtension): void {
            remove_filter('upload_mimes', $addMimes);
            remove_filter('wp_check_filetype_and_ext', $trustExtension, 10);
        };
    }

    /**
     * @param  array<string, mixed> $file
     */
    private function store(array $file): WP_REST_Response|WP_Error
    {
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
            return $this->error(
                'invalid_type',
                'Only .csv, .json, .jsonl, .ndjson, .xml and .xlsx files are allowed',
                400,
            );
        }

        if ($fileSize > wp_max_upload_size()) {
            return $this->error('file_too_large', 'File exceeds maximum upload size', 413);
        }

        try {
            $folder = PrivateFolder::forSite()->dir(self::FOLDER);
        } catch (RuntimeException) {
            return $this->error('upload_failed', 'The import files folder could not be created', 500);
        }
        // The upload goes in the plugin's own protected folder, under a random name, never in the public month folder.
        $toFolder = static function (array $uploads) use ($folder): array {
            $uploads['path'] = $folder;
            $uploads['subdir'] = '/' . PrivateFolder::NAME . '/' . self::FOLDER;
            $uploads['url'] = rtrim((string) ($uploads['baseurl'] ?? ''), '/') . $uploads['subdir'];
            $uploads['error'] = false;

            return $uploads;
        };
        $overrides = [
            'test_form' => false,
            'unique_filename_callback' => static fn (string $dir, string $name, string $ext): string =>
                PrivateFolder::randomName($ext),
        ];
        add_filter('upload_dir', $toFolder, PHP_INT_MAX);
        try {
            // wp_handle_upload() lives in wp-admin/includes/file.php, which WordPress does not load for REST requests.
            // Its checks (type, size, the `upload_dir` above) are core's; a plugin hooked on its `wp_handle_upload`
            // filter, such as a media offloader, sees the private file too, as with any upload it handles.
            if (! function_exists('wp_handle_upload')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            $uploaded = wp_handle_upload($file, $overrides);
        } finally {
            remove_filter('upload_dir', $toFolder, PHP_INT_MAX);
        }
        if (! isset($uploaded['file']) || isset($uploaded['error'])) {
            $msg = isset($uploaded['error']) ? (string) $uploaded['error'] : 'Upload failed';
            return $this->error('upload_failed', $msg, 500);
        }

        $path = (string) $uploaded['file'];
        $id = $this->files->create([
            'name'     => $originalName,
            'filename' => basename($path),
            'path'     => $path,
            'type'     => (string) $mime,
            'size'     => $fileSize,
        ]);

        return $this->success($this->files->find($id), 201);
    }
}
