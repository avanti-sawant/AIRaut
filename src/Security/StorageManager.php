<?php
declare(strict_types=1);

class StorageManager
{
    private string $projectRoot;

    public function __construct(?string $projectRoot = null)
    {
        $this->projectRoot = $projectRoot ?? dirname(__DIR__, 2);
    }

    private function isPathInside(string $candidateRealPath, ?string $boundaryRealPath): bool
    {
        if ($boundaryRealPath === null || $boundaryRealPath === '' || $boundaryRealPath === false) {
            return false;
        }
        $normCandidate = rtrim(str_replace('\\', '/', $candidateRealPath), '/');
        $normBoundary = rtrim(str_replace('\\', '/', $boundaryRealPath), '/');
        if ($normBoundary === '') {
            return false;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $normCandidate = strtolower($normCandidate);
            $normBoundary = strtolower($normBoundary);
        }
        return $normCandidate === $normBoundary
            || strpos($normCandidate . '/', $normBoundary . '/') === 0;
    }

    private function resolveDefaultPrivateDirectory(): string
    {
        $realProject = realpath($this->projectRoot) ?: $this->projectRoot;
        $docRootRaw = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $realDocRoot = $docRootRaw !== '' ? (realpath($docRootRaw) ?: $docRootRaw) : '';

        $anchor = $realProject;
        for ($i = 0; $i < 6; $i++) {
            $parent = dirname($anchor);
            if ($parent === $anchor || $parent === '' || $parent === '.' || $parent === '/') {
                break;
            }
            $insideDoc = $realDocRoot !== '' && $this->isPathInside($parent, $realDocRoot);
            $insideProj = $this->isPathInside($parent, $realProject);
            if (!$insideDoc && !$insideProj) {
                return rtrim(str_replace('\\', '/', $parent), '/') . '/airaut_private_storage/submissions';
            }
            $anchor = $parent;
        }

        return rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/airaut_private_storage/submissions';
    }

    public function getBaseDirectory(): string
    {
        $configured = trim((string) airaut_config('upload_dir', ''));
        $targetDir = $configured !== ''
            ? rtrim(str_replace('\\', '/', $configured), '/')
            : $this->resolveDefaultPrivateDirectory();

        if ($targetDir === '') {
            throw new RuntimeException('Private upload storage path is not configured.');
        }

        $realProject = realpath($this->projectRoot) ?: null;
        $docRootRaw = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $realDocRoot = $docRootRaw !== '' ? (realpath($docRootRaw) ?: null) : null;

        if ($this->isPathInside($targetDir, $realProject) || $this->isPathInside($targetDir, $realDocRoot)) {
            throw new RuntimeException('Upload storage must be outside the web document root.');
        }

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Private upload storage is unavailable. Configure AIRAUT_UPLOAD_DIR outside the web document root.');
        }

        $realStorage = realpath($targetDir);
        if ($realStorage === false || !is_dir($realStorage) || !is_writable($realStorage)) {
            throw new RuntimeException('Private upload storage must exist and be writable.');
        }

        if ($this->isPathInside($realStorage, $realProject) || $this->isPathInside($realStorage, $realDocRoot)) {
            throw new RuntimeException('Upload storage resolved inside the web document root and was rejected.');
        }

        return $realStorage;
    }

    public function storeSubmissionFile(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('The file upload failed. Please try again.');
        }

        $size = (int) ($file['size'] ?? 0);
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name']) || $size <= 0 || $size > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('Please choose a valid file of 10 MB or less.');
        }

        $allowed = [
            'pdf'  => ['application/pdf'],
            'doc'  => ['application/msword', 'application/octet-stream'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
            'ppt'  => ['application/vnd.ms-powerpoint', 'application/octet-stream'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
            'xls'  => ['application/vnd.ms-excel', 'application/octet-stream'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'zip'  => ['application/zip', 'application/x-zip-compressed'],
        ];

        $extension = strtolower(pathinfo(basename((string) ($file['name'] ?? '')), PATHINFO_EXTENSION));
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($file['tmp_name']);

        if (!isset($allowed[$extension]) || !in_array($mime, $allowed[$extension], true)) {
            throw new InvalidArgumentException('Unsupported file type. Please upload an accepted PDF, Office document, image, or ZIP file.');
        }

        $targetDir = $this->getBaseDirectory();
        $storedName = bin2hex(random_bytes(16)) . '.' . $extension;
        $physicalPath = $targetDir . DIRECTORY_SEPARATOR . $storedName;

        if (!move_uploaded_file($file['tmp_name'], $physicalPath)) {
            throw new RuntimeException('Unable to store the uploaded file.');
        }
        @chmod($physicalPath, 0640);

        return [
            'file_reference' => 'submissions/' . $storedName,
            'physical_path' => $physicalPath,
        ];
    }

    public function resolvePhysicalPath(?string $storedReference): ?string
    {
        $ref = trim((string) $storedReference);
        if ($ref === '') {
            return null;
        }
        $safeName = basename(str_replace('\\', '/', $ref));
        if ($safeName === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $safeName)) {
            return null;
        }

        try {
            $privatePath = $this->getBaseDirectory() . DIRECTORY_SEPARATOR . $safeName;
            if (is_file($privatePath)) {
                return $privatePath;
            }
        } catch (Throwable $e) {
            error_log('AIraut StorageManager private lookup warning: ' . $e->getMessage());
        }

        $legacyDir = realpath($this->projectRoot . '/uploads/submissions');
        if ($legacyDir !== false) {
            $legacyCandidate = realpath($legacyDir . DIRECTORY_SEPARATOR . $safeName);
            if ($legacyCandidate !== false && $this->isPathInside($legacyCandidate, $legacyDir) && is_file($legacyCandidate)) {
                return $legacyCandidate;
            }
        }

        return null;
    }
}
