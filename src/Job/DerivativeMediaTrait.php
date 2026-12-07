<?php declare(strict_types=1);

namespace DerivativeMedia\Job;

use Laminas\Filter\RealPath;
use Omeka\Entity\Media;
use Omeka\Entity\Resource;

trait DerivativeMediaTrait
{
    /**
     * @var string
     */
    protected $basePath;

    /**
     * @var \Omeka\Stdlib\Cli
     */
    protected $cli;

    /**
     * @var \Doctrine\ORM\EntityManager
     */
    protected $entityManager;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    /**
     * @var \Omeka\File\Store\StoreInterface
     */
    protected $store;

    /**
     * @var \Omeka\File\TempFileFactory
     */
    protected $tempFileFactory;

    /**
     * @var bool
     */
    protected $hasFfmpeg;

    /**
     * @var bool
     */
    protected $hasGhostscript;

    /**
     * @var bool
     */
    protected $hasImageMagick;

    /**
     * @var array
     */
    protected $converters;

    /**
     * Action on the original file after derivation, by type (audio, video).
     *
     * @var array
     */
    protected $originalActions = [];

    /**
     * @var string|false|null
     */
    protected $ffprobePath;

    /**
     * @var \Common\Stdlib\FileLock|null
     */
    protected $fileLock;

    /**
     * Set when the last media was skipped: locked or already processed.
     *
     * @var bool
     */
    protected $isMediaSkipped = false;

    protected function initialize()
    {
        $services = $this->getServiceLocator();
        $this->logger = $services->get('Omeka\Logger');

        $plugins = $services->get('ControllerPluginManager');
        $checkFfmpeg = $plugins->get('checkFfmpeg');
        $checkGhostscript = $plugins->get('checkGhostscript');
        $checkImageMagick = $plugins->get('checkImageMagick');
        $this->hasFfmpeg = $checkFfmpeg();
        $this->hasGhostscript = $checkGhostscript();
        $this->hasImageMagick = $checkImageMagick();

        if (!$this->hasFfmpeg && !$this->hasGhostscript && !$this->hasImageMagick) {
            $message = new \Omeka\Stdlib\Message(
                'The command-line utility "ffmpeg", "gs" (ghostscript), and/or "convert"/"magick" (ImageMagick) should be installed and should be available in the cli path to make derivatives.' // @translate
            );
            $this->logger->err($message);
            return;
        }

        $removeCommented = function ($v, $k) {
            return !empty($v) && mb_strlen(trim($k)) && mb_substr(trim($k), 0, 1) !== '#';
        };
        $settings = $services->get('Omeka\Settings');
        $this->converters['image'] = array_filter($settings->get('derivativemedia_converters_image', []), $removeCommented, ARRAY_FILTER_USE_BOTH);
        $this->converters['audio'] = array_filter($settings->get('derivativemedia_converters_audio', []), $removeCommented, ARRAY_FILTER_USE_BOTH);
        $this->converters['video'] = array_filter($settings->get('derivativemedia_converters_video', []), $removeCommented, ARRAY_FILTER_USE_BOTH);
        $this->converters['pdf'] = array_filter($settings->get('derivativemedia_converters_pdf', []), $removeCommented, ARRAY_FILTER_USE_BOTH);
        $this->originalActions = [
            'audio' => (string) $settings->get('derivativemedia_original_audio', 'keep'),
            'video' => (string) $settings->get('derivativemedia_original_video', 'keep'),
        ];
        if (empty(array_filter($this->converters))) {
            return false;
        }

        // Security checks all converters one time.
        foreach ($this->converters as $type => $converters) {
            foreach ($converters as $pattern => $command) {
                $command = trim($command);
                $pattern = trim($pattern);

                // FIXME How to secure admin-defined command? Move to config file? Create an intermediate shell script? Currently, most important characters are forbidden already and righs are the web server ones.
                if (!mb_strlen($command)
                    || mb_strpos($command, 'sudo') !== false
                    || mb_strpos($command, '$') !== false
                    || mb_strpos($command, '<') !== false
                    || mb_strpos($command, '>') !== false
                    || mb_strpos($command, ';') !== false
                    || mb_strpos($command, '&') !== false
                    || mb_strpos($command, '|') !== false
                    || mb_strpos($command, '%') !== false
                    || mb_strpos($command, '"') !== false
                    || mb_strpos($command, '\\') !== false
                    || mb_strpos($command, '..') !== false
                ) {
                    $this->logger->err(
                        'The derivative command "{command}" for {type} contains forbidden characters [$<>;&|%"\\..].', // @translate
                        ['command' => $command, 'type' => $type]
                    );
                    return false;
                }

                if (!mb_strlen($pattern)
                    || mb_strpos($pattern, '/{filename}.') === false
                    || mb_substr($pattern, 0, 1) === '/'
                    || mb_strpos($pattern, '..') !== false
                ) {
                    $this->logger->err(
                        'The derivative pattern "{pattern}" for {type} does not create a real path.', // @translate
                        ['pattern' => $pattern, 'type' => $type]
                    );
                    return false;
                }
            }
        }

        // Note: ffmpeg supports urls as input and output.
        $this->store = $services->get('Omeka\File\Store');
        if (!($this->store instanceof \Omeka\File\Store\Local)) {
            $this->logger->err(
                'A local store is required to derivate media currently.' // @translate
            );
            return false;
        }

        $this->basePath = $services->get('Config')['file_store']['local']['base_path'] ?: (OMEKA_PATH . '/files');
        $this->cli = $services->get('Omeka\Cli');
        $this->tempFileFactory = $services->get('Omeka\File\TempFileFactory');
        $this->entityManager = $services->get('Omeka\EntityManager');

        return true;
    }

    protected function derivateMedia(Resource $media): bool
    {
        static $errorFfmpeg = false;
        static $errorGhostscript = false;
        static $errorImageMagick = false;

        $this->isMediaSkipped = $this->isOriginalProcessed($media);
        if ($this->isMediaSkipped) {
            return false;
        }

        $mediaType = (string) $media->getMediaType();
        $mainMediaType = strtok($mediaType, '/');
        $commonType = in_array($mainMediaType, ['image', 'audio', 'video'])
            ? $mainMediaType
            : ($mediaType === 'application/pdf' ? 'pdf' : null);

        if (empty($this->converters[$commonType])) {
            return false;
        }

        if (in_array($commonType, ['audio', 'video']) && !$this->hasFfmpeg) {
            if (!$errorFfmpeg) {
                $errorFfmpeg = true;
                $message = new \Omeka\Stdlib\Message(
                    'The command-line utility "ffmpeg" should be installed and should be available in the cli path to make derivatives.' // @translate
                );
                $this->logger->err($message);
            }
            return false;
        }

        if ($commonType === 'pdf' && !$this->hasGhostscript) {
            if (!$errorGhostscript) {
                $errorGhostscript = true;
                $message = new \Omeka\Stdlib\Message(
                    'The command-line utility "gs" (ghostscript) should be installed and should be available in the cli path to make derivatives.' // @translate
                );
                $this->logger->err($message);
            }
            return false;
        }

        if ($commonType === 'image' && !$this->hasImageMagick) {
            if (!$errorImageMagick) {
                $errorImageMagick = true;
                $message = new \Omeka\Stdlib\Message(
                    'The command-line utility "magick" or "convert" (ImageMagick) should be installed and should be available in the cli path to make image derivatives.' // @translate
                );
                $this->logger->err($message);
            }
            return false;
        }

        return $this->withMediaLock($media, fn () => $this->derivateMediaLocked($media, $commonType));
    }

    /**
     * Run a process on a media locked against the other jobs.
     *
     * Another job may process the same media, for example when the item is
     * saved again during the encoding. A locked media is skipped.
     */
    protected function withMediaLock(Resource $media, callable $process): bool
    {
        $lockPath = $this->basePath . '/original/' . $media->getStorageId();
        $fileLock = $this->getFileLock();
        if (!$fileLock->acquire($lockPath)) {
            $this->isMediaSkipped = true;
            $this->logger->notice(
                'Media #{media_id}: skipped, because it is being processed by another job.', // @translate
                ['media_id' => $media->getId()]
            );
            return false;
        }

        try {
            // The entity may be stale when another job processed it before the
            // lock.
            if ($this->entityManager->contains($media)) {
                $this->entityManager->refresh($media);
            }
            $this->isMediaSkipped = $this->isOriginalProcessed($media);
            return !$this->isMediaSkipped && $process();
        } finally {
            $fileLock->release($lockPath);
        }
    }

    /**
     * Create the derivatives of a media locked by the current process.
     */
    protected function derivateMediaLocked(Resource $media, string $commonType): bool
    {
        $filename = $media->getFilename();
        $sourcePath = $this->basePath . '/original/' . $filename;

        if (!file_exists($sourcePath)) {
            $this->logger->warn(
                'Media #{media_id}: the original file does not exist ({filename})', // @translate
                ['media_id' => $media->getId(), 'filename' => 'original/' . $filename]
            );
            return false;
        }

        if (!is_readable($sourcePath)) {
            $this->logger->warn(
                'Media #{media_id}: the original file is not readable ({filename}).', // @translate
                ['media_id' => $media->getId(), 'filename' => 'original/' . $filename]
            );
            return false;
        }

        $realpath = new RealPath(false);

        $isComplete = true;
        $storageId = $media->getStorageId();
        foreach ($this->converters[$commonType] as $pattern => $command) {
            if ($this->shouldStop()) {
                $this->logger->warn(
                    'Media #{media_id}: Process stopped.', // @translate
                    ['media_id' => $media->getId()]
                );
                return false;
            }

            $command = trim($command);
            $pattern = trim($pattern);

            $folder = mb_substr($pattern, 0, mb_strpos($pattern, '/{filename}.'));
            $basename = str_replace('{filename}', $storageId, mb_substr($pattern, mb_strpos($pattern, '/{filename}.') + 1));
            $storageName = $folder . '/' . $basename;
            $derivativePath = $this->basePath . '/' . $storageName;

            if ($folder === 'original') {
                $this->logger->err(
                    'Media #{media_id}: the output cannot be the original folder.', // @translate
                    ['media_id' => $media->getId(), 'pattern' => $pattern]
                );
                return false;
            }

            // Another security check.
            if ($derivativePath !== $realpath->filter($derivativePath)) {
                $this->logger->err(
                    'Media #{media_id}: the derivative pattern "{pattern}" does not create a real path.', // @translate
                    ['media_id' => $media->getId(), 'pattern' => $pattern]
                );
                return false;
            }

            if (file_exists($derivativePath) && !is_writeable($derivativePath)) {
                $this->logger->warn(
                    'Media #{media_id}: derivative media is not writeable ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
                $isComplete = false;
                continue;
            }

            // The path can contain a directory (module Archive repertory).
            // TODO To be removed: this is managed by the store anyway.
            $dirpath = dirname($derivativePath);
            if (file_exists($dirpath)) {
                if (!is_dir($dirpath) || !is_writeable($dirpath)) {
                    $this->logger->warn(
                        'Media #{media_id}: derivative media is not writeable ({filename}).', // @translate
                        ['media_id' => $media->getId(), 'filename' => $storageName]
                    );
                    $isComplete = false;
                    continue;
                }
            } else {
                $result = @mkdir($dirpath, 0755, true);
                if (!$result) {
                    $this->logger->err(
                        'Media #{media_id}: derivative media is not writeable ({filename}).', // @translate
                        ['media_id' => $media->getId(), 'filename' => $storageName]
                    );
                    $isComplete = false;
                    continue;
                }
            }

            // An existing derivative may be the only copy of the file.
            if (!is_file($sourcePath)) {
                $this->logger->warn(
                    'Media #{media_id}: the original file does not exist ({filename})', // @translate
                    ['media_id' => $media->getId(), 'filename' => 'original/' . $filename]
                );
                return false;
            }

            $mediaData = $media->getData();

            // Remove existing file in order to keep database sync in all cases.
            $fileExists = file_exists($derivativePath);
            if ($folder !== 'original'
                && ($fileExists
                    || (!empty($mediaData['derivative']) && array_key_exists($folder, $mediaData['derivative']))
                )
            ) {
                if ($fileExists) {
                    $this->store->delete($storageName);
                }
                $this->storeMetadata($media, $folder, null, null);
                $this->entityManager->persist($media);
                $this->entityManager->flush();
                $this->logger->info(
                    'Media #{media_id}: existing derivative media removed ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
            }

            $this->logger->info(
                'Media #{media_id}: creating derivative media "{filename}".', // @translate
                ['media_id' => $media->getId(), 'filename' => $storageName]
            );

            $tempFile = $this->tempFileFactory->build();
            $tempPath = $tempFile->getTempPath() . '.' . pathinfo($basename, PATHINFO_EXTENSION);
            $tempFile->delete();
            $tempFile->setTempPath($tempPath);

            if ($commonType === 'pdf') {
                $command = sprintf('gs -sDEVICE=pdfwrite -dNOPAUSE -dQUIET -dBATCH %1$s -o %2$s %3$s', $command, escapeshellarg($tempPath), escapeshellarg($sourcePath));
            } elseif ($commonType === 'image') {
                // Use magick (v7+) if available, else convert (v6).
                $bin = !shell_exec('hash magick 2>&- || echo 1') ? 'magick' : 'convert';
                $command = sprintf('%1$s %2$s %3$s %4$s', $bin, escapeshellarg($sourcePath), $command, escapeshellarg($tempPath));
            } else {
                $command = sprintf('ffmpeg -i %1$s %2$s %3$s', escapeshellarg($sourcePath), $command, escapeshellarg($tempPath));
            }

            $output = $this->cli->execute($command);

            // Errors are already logged only with proc_open(), not exec().
            if (false === $output) {
                $this->logger->err(
                    'Media #{media_id}: derivative media cannot be created ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
                @unlink($tempPath);
                $isComplete = false;
                continue;
            }

            if (strlen($output)) {
                $this->logger->info(
                    'Media #{media_id}: Output results for "{filename}":
{output}', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName, 'output' => $output]
                );
            }

            if (!file_exists($tempPath) || !filesize($tempPath)) {
                $this->logger->err(
                    'Media #{media_id}: derivative media is empty ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
                @unlink($tempPath);
                $isComplete = false;
                continue;
            }

            $mediaType = $tempFile->getMediaType();
            if (($commonType === 'image' && strtok($mediaType, '/') !== 'image')
                || (in_array($commonType, ['audio', 'video']) && !in_array(strtok($mediaType, '/'), ['audio', 'video']))
                || ($commonType === 'pdf' && $mediaType !== 'application/pdf')
            ) {
                $this->logger->err(
                    'Media #{media_id}: derivative media is not an image, audio, video, or pdf, but "{mediatype}" ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'mediatype' => $mediaType, 'filename' => $storageName]
                );
                $tempFile->delete();
                return false;
            }

            try {
                $this->store->put($tempPath, $storageName);
            } catch (\Omeka\File\Exception\RuntimeException $e) {
                $this->logger->err(
                    'Media #{media_id}: derivative media cannot be stored ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
                $tempFile->delete();
                $isComplete = false;
                continue;
            }

            $tempFile->delete();

            $this->storeMetadata($media, $folder, $basename, $mediaType);

            $this->entityManager->persist($media);
            $this->entityManager->flush();

            $this->logger->info(
                'Media #{media_id}: derivative media created ({filename}).', // @translate
                ['media_id' => $media->getId(), 'filename' => $storageName]
            );
        }

        if ($isComplete
            && $media instanceof Media
            && in_array($commonType, ['audio', 'video'])
        ) {
            $this->processOriginal($media, $commonType);
        }

        unset($media);
        return true;
    }

    /**
     * Keep, replace or delete the original file once derivatives are valid.
     *
     * The action is irreversible, so it is applied only when every derivative
     * configured for the type exists, is recorded and has the same duration.
     */
    protected function processOriginal(Media $media, string $commonType): void
    {
        $action = $this->originalActions[$commonType] ?? 'keep';
        if (!in_array($action, ['replace', 'delete'], true)
            || empty($this->converters[$commonType])
            || !$this->isManaged($media)
        ) {
            return;
        }

        $mediaData = $media->getData() ?: [];
        if (!empty($mediaData['derivative_original'])) {
            return;
        }

        $mediaId = $media->getId();
        $filename = $media->getFilename();
        $sourcePath = $this->basePath . '/original/' . $filename;
        if (!is_file($sourcePath)) {
            return;
        }

        $sourceDuration = $this->mediaDuration($sourcePath);
        if ($sourceDuration === null) {
            $this->logger->warn(
                'Media #{media_id}: the duration of the original file cannot be determined, so it is kept ({filename}).', // @translate
                ['media_id' => $mediaId, 'filename' => 'original/' . $filename]
            );
            return;
        }

        $sourceStreams = $this->mediaStreams($sourcePath);
        if (!$sourceStreams) {
            $this->logger->warn(
                'Media #{media_id}: the tracks of the original file cannot be determined, so it is kept ({filename}).', // @translate
                ['media_id' => $mediaId, 'filename' => 'original/' . $filename]
            );
            return;
        }

        $storageId = $media->getStorageId();
        $derivatives = [];
        foreach (array_keys($this->converters[$commonType]) as $pattern) {
            $pattern = trim((string) $pattern);
            $position = mb_strpos($pattern, '/{filename}.');
            $folder = mb_substr($pattern, 0, $position);
            $basename = str_replace('{filename}', $storageId, mb_substr($pattern, $position + 1));
            $storageName = $folder . '/' . $basename;
            $derivativePath = $this->basePath . '/' . $storageName;
            if ($folder === 'original'
                || ($mediaData['derivative'][$folder]['filename'] ?? null) !== $basename
                || !$this->isValidDerivative($derivativePath, $sourceDuration, $sourceStreams, $commonType)
            ) {
                $this->logger->warn(
                    'Media #{media_id}: the derivative file is missing or invalid, so the original file is kept ({filename}).', // @translate
                    ['media_id' => $mediaId, 'filename' => $storageName]
                );
                return;
            }
            $derivatives[$folder] = [
                'basename' => $basename,
                'storage_name' => $storageName,
                'path' => $derivativePath,
            ];
        }

        // Files are removed only after the flush: an orphan file is safer than
        // a media pointing to a missing file.
        $folder = null;
        $newFilename = $filename;
        $obsoletes = ['original/' . $filename];
        if ($action === 'replace') {
            $folder = (string) array_key_first($derivatives);
            if (!$this->replaceOriginal($media, $folder, $derivatives[$folder])) {
                return;
            }
            $newFilename = $media->getFilename();
            $obsoletes = $newFilename === $filename
                ? [$derivatives[$folder]['storage_name']]
                : ['original/' . $filename, $derivatives[$folder]['storage_name']];
        } else {
            $media->setHasOriginal(false);
        }

        $mediaData = $media->getData() ?: [];
        $mediaData['derivative_original'] = [
            'action' => $action,
            'folder' => $folder,
            'date' => (new \DateTime())->format('Y-m-d H:i:s'),
        ];
        $media->setData($mediaData);
        try {
            $this->entityManager->persist($media);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            if ($action === 'replace' && $newFilename === $filename) {
                $this->logger->err(
                    'Media #{media_id}: the original file was replaced by its derivative, but the media cannot be saved, so its size and hash are obsolete ({filename}).', // @translate
                    ['media_id' => $mediaId, 'filename' => 'original/' . $filename]
                );
                throw $e;
            }
            // The old original is still there, so the new one is an orphan.
            if ($newFilename !== $filename) {
                @unlink($this->basePath . '/original/' . $newFilename);
            }
            $this->logger->err(
                'Media #{media_id}: the media cannot be saved, so the original file is kept ({filename}).', // @translate
                ['media_id' => $mediaId, 'filename' => 'original/' . $filename]
            );
            throw $e;
        }

        foreach ($obsoletes as $storageName) {
            try {
                $this->store->delete($storageName);
            } catch (\Omeka\File\Exception\RuntimeException $e) {
                $this->logger->err(
                    'Media #{media_id}: an obsolete file cannot be deleted ({filename}).', // @translate
                    ['media_id' => $mediaId, 'filename' => $storageName]
                );
            }
        }

        if ($action === 'replace') {
            $this->logger->notice(
                'Media #{media_id}: original file "{filename}" replaced by "{new_filename}".', // @translate
                ['media_id' => $mediaId, 'filename' => 'original/' . $filename, 'new_filename' => 'original/' . $newFilename]
            );
        } else {
            $this->logger->notice(
                'Media #{media_id}: original file "{filename}" deleted.', // @translate
                ['media_id' => $mediaId, 'filename' => 'original/' . $filename]
            );
        }
    }

    /**
     * Set a derivative as original and update the media, without flush.
     *
     * The derivative is copied under a temporary name, checked, then renamed,
     * so an original with the same name is overwritten only by a valid file.
     * The obsolete files are deleted by the caller after the flush.
     */
    protected function replaceOriginal(Media $media, string $folder, array $derivative): bool
    {
        $mediaId = $media->getId();
        $derivativePath = $derivative['path'];

        if (!$this->store instanceof \Omeka\File\Store\Local) {
            $this->logger->warn(
                'Media #{media_id}: a local store is required to replace the original file, so it is kept.', // @translate
                ['media_id' => $mediaId]
            );
            return false;
        }

        $tempFile = $this->tempFileFactory->build();
        $tempFile->delete();
        $tempFile->setTempPath($derivativePath);
        $mediaType = (string) $tempFile->getMediaType();
        $sha256 = hash_file('sha256', $derivativePath);
        $size = filesize($derivativePath);
        if (strtok($mediaType, '/') !== strtok((string) $media->getMediaType(), '/') || !$sha256 || !$size) {
            $this->logger->warn(
                'Media #{media_id}: the derivative file is missing or invalid, so the original file is kept ({filename}).', // @translate
                ['media_id' => $mediaId, 'filename' => $derivative['storage_name']]
            );
            return false;
        }

        $extension = pathinfo($derivative['basename'], PATHINFO_EXTENSION);
        $newFilename = $media->getStorageId() . '.' . $extension;
        $newPath = $this->basePath . '/original/' . $newFilename;
        $tempStorageName = 'original/' . $newFilename . '.derivativemedia.tmp';
        $tempPath = $this->basePath . '/' . $tempStorageName;

        try {
            $this->store->put($derivativePath, $tempStorageName);
            $isStored = $this->isSameFile($tempPath, $sha256, $size)
                && rename($tempPath, $newPath);
        } catch (\Omeka\File\Exception\RuntimeException $e) {
            $isStored = false;
        }

        if (!$isStored) {
            @unlink($tempPath);
            $this->logger->err(
                'Media #{media_id}: the derivative file cannot be stored as original ({filename}).', // @translate
                ['media_id' => $mediaId, 'filename' => 'original/' . $newFilename]
            );
            return false;
        }

        $media->setExtension($extension);
        $media->setMediaType($mediaType);
        $media->setSize($size);
        $media->setSha256($sha256);
        $this->storeMetadata($media, $folder, null, null);

        return true;
    }

    /**
     * Check a file has the expected size and sha256.
     */
    protected function isSameFile(string $filepath, string $sha256, int $size): bool
    {
        clearstatcache(true, $filepath);
        return is_file($filepath)
            && filesize($filepath) === $size
            && hash_file('sha256', $filepath) === $sha256;
    }

    /**
     * Check a derivative has the main type, the tracks and the duration of the
     * source.
     *
     * The tracks are checked, because the media type is the one of the
     * container: a webm without video (-vn) is still "video/webm".
     */
    protected function isValidDerivative(string $derivativePath, ?float $sourceDuration, array $sourceStreams, string $mainMediaType): bool
    {
        if ($sourceDuration === null
            || !is_file($derivativePath)
            || !is_readable($derivativePath)
            || !filesize($derivativePath)
        ) {
            return false;
        }
        $tempFile = $this->tempFileFactory->build();
        $tempFile->delete();
        $tempFile->setTempPath($derivativePath);
        if (strtok((string) $tempFile->getMediaType(), '/') !== $mainMediaType) {
            return false;
        }
        $streams = $this->mediaStreams($derivativePath);
        if ($streams === null || array_diff($sourceStreams, $streams)) {
            return false;
        }
        $duration = $this->mediaDuration($derivativePath);
        return $duration !== null
            && abs($sourceDuration - $duration) <= max(1.0, $sourceDuration * 0.002);
    }

    /**
     * Check if the original file was already replaced or deleted, with a log.
     */
    protected function isOriginalProcessed(Resource $media): bool
    {
        if (!$media instanceof Media || empty($media->getData()['derivative_original'])) {
            return false;
        }
        $this->logger->info(
            'Media #{media_id}: skipped, because the original file was already processed after derivation ({action}).', // @translate
            ['media_id' => $media->getId(), 'action' => $media->getData()['derivative_original']['action'] ?? '']
        );
        return true;
    }

    protected function getFileLock(): \Common\Stdlib\FileLock
    {
        if (!$this->fileLock) {
            $this->fileLock = new \Common\Stdlib\FileLock($this->basePath . '/.locks');
        }
        return $this->fileLock;
    }

    /**
     * Get the duration in seconds of an audio or video file via ffprobe.
     */
    protected function mediaDuration(string $filepath): ?float
    {
        if ($this->ffprobePath === null) {
            $this->ffprobePath = $this->cli->getCommandPath('ffprobe') ?: false;
        }
        if (!$this->ffprobePath) {
            return null;
        }
        $output = $this->cli->execute(sprintf(
            '%s -v error -show_entries format=duration -of default=nw=1:nk=1 %s',
            escapeshellarg(trim($this->ffprobePath)),
            escapeshellarg($filepath)
        ));
        $output = $output === false ? '' : trim($output);
        return is_numeric($output) && (float) $output > 0 ? (float) $output : null;
    }

    /**
     * Get the types of the tracks of an audio or video file via ffprobe.
     *
     * The cover of an audio file is a video track marked "attached_pic", so it
     * is skipped.
     *
     * @return string[]|null Sorted unique types ("audio", "video").
     */
    protected function mediaStreams(string $filepath): ?array
    {
        if ($this->ffprobePath === null) {
            $this->ffprobePath = $this->cli->getCommandPath('ffprobe') ?: false;
        }
        if (!$this->ffprobePath) {
            return null;
        }
        $output = $this->cli->execute(sprintf(
            '%s -v error -show_entries stream=codec_type:stream_disposition=attached_pic -of csv=p=0 %s',
            escapeshellarg(trim($this->ffprobePath)),
            escapeshellarg($filepath)
        ));
        if ($output === false) {
            return null;
        }
        $types = [];
        foreach (preg_split('~\R~', trim($output)) as $line) {
            [$type, $isAttachedPic] = array_pad(explode(',', trim($line)), 2, '0');
            if (in_array($type, ['audio', 'video'], true) && $isAttachedPic !== '1') {
                $types[$type] = $type;
            }
        }
        sort($types);
        return $types;
    }

    protected function checkFilesAndStoreMetadata(Resource $media): bool
    {
        $this->isMediaSkipped = $this->isOriginalProcessed($media);
        if ($this->isMediaSkipped) {
            return false;
        }

        $mainMediaType = strtok((string) $media->getMediaType(), '/');
        if (empty($this->converters[$mainMediaType])) {
            return false;
        }

        return $this->withMediaLock($media, fn () => $this->checkFilesAndStoreMetadataLocked($media, $mainMediaType));
    }

    protected function checkFilesAndStoreMetadataLocked(Resource $media, string $mainMediaType): bool
    {

        $filename = $media->getFilename();
        $sourcePath = $this->basePath . '/original/' . $filename;

        if (!file_exists($sourcePath)) {
            $this->logger->warn(
                'Media #{media_id}: the original file does not exist ({filename})', // @translate
                ['media_id' => $media->getId(), 'filename' => 'original/' . $filename]
            );
            return false;
        }

        if (!is_readable($sourcePath)) {
            $this->logger->warn(
                'Media #{media_id}: the original file is not readable ({filename}).', // @translate
                ['media_id' => $media->getId(), 'filename' => 'original/' . $filename]
            );
            return false;
        }

        $realpath = new RealPath(false);

        $storageId = $media->getStorageId();
        foreach ($this->converters[$mainMediaType] as $pattern => $command) {
            if ($this->shouldStop()) {
                $this->logger->warn(
                    'Media #{media_id}: Process stopped.', // @translate
                    ['media_id' => $media->getId()]
                );
                return false;
            }

            $command = trim($command);
            $pattern = trim($pattern);

            $folder = mb_substr($pattern, 0, mb_strpos($pattern, '/{filename}.'));
            $basename = str_replace('{filename}', $storageId, mb_substr($pattern, mb_strpos($pattern, '/{filename}.') + 1));
            $storageName = $folder . '/' . $basename;
            $derivativePath = $this->basePath . '/' . $storageName;

            if ($folder === 'original') {
                $this->logger->err(
                    'Media #{media_id}: the output cannot be the original folder.', // @translate
                    ['media_id' => $media->getId(), 'pattern' => $pattern]
                );
                return false;
            }

            // Another security check.
            if ($derivativePath !== $realpath->filter($derivativePath)) {
                $this->logger->err(
                    'Media #{media_id}: the derivative pattern "{pattern}" does not create a real path.', // @translate
                    ['media_id' => $media->getId(), 'pattern' => $pattern]
                );
                return false;
            }

            if (!file_exists($derivativePath)) {
                $this->storeMetadata($media, $folder, null, null);
                $this->entityManager->persist($media);
                $this->entityManager->flush();
                continue;
            }

            if (!is_readable($derivativePath)) {
                $this->storeMetadata($media, $folder, null, null);
                $this->entityManager->persist($media);
                $this->entityManager->flush();
                $this->logger->err(
                    'Media #{media_id}: the derivative file is not readable ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
                continue;
            }

            if (!filesize($derivativePath)) {
                $this->storeMetadata($media, $folder, null, null);
                $this->entityManager->persist($media);
                $this->entityManager->flush();
                $this->logger->err(
                    'Media #{media_id}: the derivative file is empty ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'filename' => $storageName]
                );
                continue;
            }

            // Use temp file factory only to get media-type. The file is kept.
            $tempFile = $this->tempFileFactory->build();
            $tempFile->delete();
            $tempFile->setTempPath($derivativePath);
            $mediaType = $tempFile->getMediaType();

            if (!in_array(strtok($mediaType, '/'), ['audio', 'video']) && $mediaType !== 'application/pdf') {
                $this->storeMetadata($media, $folder, null, null);
                $this->entityManager->persist($media);
                $this->entityManager->flush();
                $this->logger->err(
                    'Media #{media_id}: derivative media is not audio, video, or pdf, but "{mediatype}" ({filename}).', // @translate
                    ['media_id' => $media->getId(), 'mediatype' => $mediaType, 'filename' => $storageName]
                );
                continue;
            }

            $this->storeMetadata($media, $folder, $basename, $mediaType);
            $this->entityManager->persist($media);
            $this->entityManager->flush();

            $this->logger->info(
                'Media #{media_id}: derivative media file metadata stored ({filename}).', // @translate
                ['media_id' => $media->getId(), 'filename' => $storageName]
            );
        }

        unset($media);
        return true;
    }

    /**
     * Store or remove data about a derivative file (no flush).
     *
     * @param Media|\DigitalObject\Entity\DigitalObject $media
     * @todo Store size for performance and hash for security. Or create a new table?
     */
    protected function storeMetadata(Media $media, string $folder, ?string $basename = null, ?string $mediaType = null)
    {
        // Prepare media data.
        $mediaData = $media->getData();

        if (empty($mediaData)) {
            $mediaData = ['derivative' => []];
        } elseif (!isset($mediaData['derivative'])) {
            $mediaData['derivative'] = [];
        }

        if (empty($basename) || empty($mediaType)) {
            unset($mediaData['derivative'][$folder]);
        } else {
            $mediaData['derivative'][$folder]['filename'] = $basename;
            $mediaData['derivative'][$folder]['type'] = $mediaType;
        }

        $media->setData($mediaData);

        return $this;
    }

    /**
     * Copy:
     * @see \DerivativeMedia\Job\DerivativeMediaTrait:::isManaged()
     * @see \DerivativeMedia\Module::isManaged()
     */
    protected function isManaged(Resource $media): bool
    {
        $mediaType = $media->getMediaType();
        // DigitalObjects are always rendered as "file"; only Media has a stored
        // renderer column to check explicitly.
        $rendererIsFile = !($media instanceof Media) || $media->getRenderer() === 'file';
        return $mediaType
            && $media->hasOriginal()
            && $rendererIsFile
            && (
                in_array(strtok($mediaType, '/'), ['image', 'audio', 'video'])
                || $mediaType === 'application/pdf'
            );
    }
}
