<?php declare(strict_types=1);

namespace DerivativeMediaTest\Job;

use Common\Stdlib\FileLock;
use CommonTest\AbstractHttpControllerTestCase;
use DerivativeMedia\Job\DerivativeMediaFile;
use DerivativeMediaTest\DerivativeMediaTestTrait;
use Laminas\Log\Logger;
use Laminas\Log\Writer\Mock as MockWriter;
use Omeka\Entity\Media;
use Omeka\Entity\Resource;

/**
 * Tests for the action on the original file after derivation.
 *
 * Files are fake and written in a temporary base path; ffmpeg and ffprobe are
 * replaced by a stubbed cli and an overridden mediaDuration().
 */
class OriginalActionTest extends AbstractHttpControllerTestCase
{
    use DerivativeMediaTestTrait;

    protected const STORAGE_ID = 'abcdef0123456789abcdef0123456789abcdef01';

    // Common part of the notices "replaced" and "deleted".
    protected const NOTICE = 'original file "{filename}"';

    protected string $basePath;

    protected MockWriter $writer;

    protected array $createdJobs = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
        $this->basePath = sys_get_temp_dir() . '/derivativemedia_original_' . bin2hex(random_bytes(6));
        mkdir($this->basePath . '/original', 0755, true);
    }

    public function tearDown(): void
    {
        $this->removeDir($this->basePath);
        $entityManager = $this->getEntityManager();
        foreach ($this->createdJobs as $jobId) {
            $jobEntity = $entityManager->find(\Omeka\Entity\Job::class, $jobId);
            if ($jobEntity) {
                $entityManager->remove($jobEntity);
            }
        }
        $entityManager->flush();
        $this->cleanupResources();
        parent::tearDown();
    }

    public function testKeepDoesNothing(): void
    {
        $media = $this->prepareMedia('mov');
        $data = $media->getData();
        $job = $this->createJob('keep');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertFileExists($this->originalPath('mov'));
        $this->assertTrue($media->hasOriginal());
        $this->assertSame($data, $media->getData());
        $this->assertSame('mov', $media->getExtension());
    }

    public function testReplaceMovesFirstDerivative(): void
    {
        $media = $this->prepareMedia('mov');
        $derivativePath = $this->derivativePath('mp4');
        $sha256 = hash_file('sha256', $derivativePath);
        $size = filesize($derivativePath);
        $job = $this->createJob('replace');
        $this->setDurations($job, 100.0, ['mp4' => 100.5, 'webm' => 99.5]);

        $this->processOriginal($job, $media);

        $this->assertFileExists($this->originalPath('mp4'));
        $this->assertFileDoesNotExist($this->originalPath('mov'));
        $this->assertFileDoesNotExist($derivativePath);
        $this->assertFileExists($this->derivativePath('webm'));
        $this->assertCount(2, $this->listFiles());
        $this->assertSame('mp4', $media->getExtension());
        $this->assertSame('video/mp4', $media->getMediaType());
        $this->assertSame($size, $media->getSize());
        $this->assertSame($sha256, $media->getSha256());
        $this->assertSame($sha256, hash_file('sha256', $this->originalPath('mp4')));
        $this->assertTrue($media->hasOriginal());
        $data = $media->getData();
        $this->assertArrayNotHasKey('mp4', $data['derivative']);
        $this->assertArrayHasKey('webm', $data['derivative']);
        $this->assertSame('replace', $data['derivative_original']['action']);
        $this->assertSame('mp4', $data['derivative_original']['folder']);
        $this->assertMatchesRegularExpression('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$~', $data['derivative_original']['date']);
        $this->assertLoggedContext('replaced by', [
            'filename' => 'original/' . self::STORAGE_ID . '.mov',
            'new_filename' => 'original/' . self::STORAGE_ID . '.mp4',
        ]);
    }

    public function testReplaceWithSameExtensionKeepsNewOriginal(): void
    {
        $media = $this->prepareMedia('mp4');
        $derivativePath = $this->derivativePath('mp4');
        $content = file_get_contents($derivativePath);
        $this->assertNotSame($content, file_get_contents($this->originalPath('mp4')));
        $job = $this->createJob('replace');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertFileExists($this->originalPath('mp4'));
        $this->assertSame($content, file_get_contents($this->originalPath('mp4')));
        $this->assertFileDoesNotExist($derivativePath);
        $this->assertSame('replace', $media->getData()['derivative_original']['action']);
    }

    /**
     * @dataProvider provideExtensions
     */
    public function testReplaceFailedVerificationKeepsOriginal(string $extension): void
    {
        $media = $this->prepareMedia($extension);
        $files = $this->listFiles();
        $job = $this->createJob('replace');
        $job->failVerification = true;
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertSame($files, $this->listFiles());
        $this->assertTrue($media->hasOriginal());
        $this->assertSame($extension, $media->getExtension());
        $this->assertArrayNotHasKey('derivative_original', $media->getData());
        $this->assertArrayHasKey('mp4', $media->getData()['derivative']);
        $this->assertLogged('cannot be stored as original');
    }

    public function provideExtensions(): array
    {
        return [
            'same extension' => ['mp4'],
            'other extension' => ['mov'],
        ];
    }

    public function testReplaceFlushFailureKeepsOldOriginal(): void
    {
        $media = $this->prepareMedia('mov');
        $files = $this->listFiles();
        $job = $this->createJob('replace');
        $job->set(['entityManager' => $this->createFailingEntityManager()]);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        try {
            $this->processOriginal($job, $media);
            $this->fail('The flush exception should be rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('flush failed', $e->getMessage());
        }

        $this->assertSame($files, $this->listFiles());
        $this->assertLogged('media cannot be saved, so the original file is kept');
        $this->assertNotLogged(self::NOTICE);
    }

    public function testReplaceSameExtensionFlushFailureLogsObsoleteMetadata(): void
    {
        $media = $this->prepareMedia('mp4');
        $content = file_get_contents($this->derivativePath('mp4'));
        $job = $this->createJob('replace');
        $job->set(['entityManager' => $this->createFailingEntityManager()]);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        try {
            $this->processOriginal($job, $media);
            $this->fail('The flush exception should be rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('flush failed', $e->getMessage());
        }

        // The content is replaced and the derivative is kept for a next run.
        $this->assertSame($content, file_get_contents($this->originalPath('mp4')));
        $this->assertFileExists($this->derivativePath('mp4'));
        $this->assertLogged('size and hash are obsolete');
        $this->assertNotLogged('so the original file is kept');
        $this->assertNotLogged(self::NOTICE);
    }

    public function testDeleteFlushFailureKeepsOriginal(): void
    {
        $media = $this->prepareMedia('mov');
        $files = $this->listFiles();
        $job = $this->createJob('delete');
        $job->set(['entityManager' => $this->createFailingEntityManager()]);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        try {
            $this->processOriginal($job, $media);
            $this->fail('The flush exception should be rethrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('flush failed', $e->getMessage());
        }

        $this->assertSame($files, $this->listFiles());
    }

    public function testDeleteRemovesOriginal(): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob('delete');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertFileDoesNotExist($this->originalPath('mov'));
        $this->assertFalse($media->hasOriginal());
        $this->assertFileExists($this->derivativePath('mp4'));
        $this->assertFileExists($this->derivativePath('webm'));
        $this->assertSame('mov', $media->getExtension());
        $data = $media->getData();
        $this->assertArrayHasKey('mp4', $data['derivative']);
        $this->assertArrayHasKey('webm', $data['derivative']);
        $this->assertSame('delete', $data['derivative_original']['action']);
        $this->assertNull($data['derivative_original']['folder']);
        $this->assertLoggedContext('" deleted.', ['filename' => 'original/' . self::STORAGE_ID . '.mov']);
        $this->assertNotLogged('replaced by');
    }

    /**
     * @dataProvider provideToleranceDurations
     */
    public function testToleranceBoundary(float $source, float $derivative, bool $isValid): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob('delete');
        $this->setDurations($job, $source, ['mp4' => $derivative, 'webm' => $derivative]);

        $this->processOriginal($job, $media);

        if ($isValid) {
            $this->assertFalse($media->hasOriginal());
            $this->assertFileDoesNotExist($this->originalPath('mov'));
        } else {
            $this->assertOriginalKept($media);
        }
    }

    public function provideToleranceDurations(): array
    {
        return [
            'minimum 1 s, inside' => [100.0, 101.0, true],
            'minimum 1 s, outside' => [100.0, 101.1, false],
            '0.2 %, inside' => [1000.0, 1002.0, true],
            '0.2 %, inside, shorter' => [1000.0, 998.0, true],
            '0.2 %, outside' => [1000.0, 1002.1, false],
            '1 %, outside' => [1000.0, 990.0, false],
        ];
    }

    /**
     * @dataProvider provideActions
     */
    public function testNoActionWhenMainMediaTypeDiffers(string $action): void
    {
        $media = $this->prepareMedia('mov');
        // An audio-only derivative (-vn) of a video.
        file_put_contents($this->derivativePath('webm'), $this->fakeContent('mp3'));
        $job = $this->createJob($action);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertOriginalKept($media);
        $this->assertLogged('derivative file is missing or invalid');
    }

    public function provideActions(): array
    {
        return [
            'replace' => ['replace'],
            'delete' => ['delete'],
        ];
    }

    public function testLockedMediaSkipped(): void
    {
        $media = $this->prepareMedia('mov');
        $otherProcess = new FileLock($this->basePath . '/.locks');
        $this->assertTrue($otherProcess->acquire($this->lockPath()));
        $files = $this->listFiles();
        $data = $media->getData();
        $job = $this->createJob('delete', true);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->assertFalse($this->invoke($job, 'derivateMedia', [$media]));

        $this->assertSame($files, $this->listFiles());
        $this->assertSame($data, $media->getData());
        $this->assertTrue($media->hasOriginal());
        $this->assertLogged('being processed by another job');

        // Once released, the media can be processed.
        $otherProcess->release($this->lockPath());
        $this->assertTrue($this->invoke($job, 'derivateMedia', [$media]));
        $this->assertFalse($media->hasOriginal());
    }

    /**
     * The metadata job uses the same lock, so it cannot overwrite the mark.
     */
    public function testMetadataOfLockedMediaSkipped(): void
    {
        $media = $this->prepareMedia('mov');
        $otherProcess = new FileLock($this->basePath . '/.locks');
        $this->assertTrue($otherProcess->acquire($this->lockPath()));
        $data = $media->getData();
        $job = $this->createJob('delete');

        $this->assertFalse($this->invoke($job, 'checkFilesAndStoreMetadata', [$media]));
        $this->assertTrue($this->readProperty($job, 'isMediaSkipped'));
        $this->assertSame($data, $media->getData());
        $this->assertLogged('being processed by another job');

        $otherProcess->release($this->lockPath());
        $this->assertTrue($this->invoke($job, 'checkFilesAndStoreMetadata', [$media]));
        $this->assertFalse($this->readProperty($job, 'isMediaSkipped'));
    }

    public function testMetadataOfMarkedMediaSkipped(): void
    {
        $media = $this->prepareMedia('mov');
        $data = $media->getData();
        $data['derivative_original'] = ['action' => 'replace', 'folder' => 'mp4', 'date' => '2026-11-26 10:00:00'];
        $media->setData($data);
        $job = $this->createJob('delete');

        $this->assertFalse($this->invoke($job, 'checkFilesAndStoreMetadata', [$media]));
        $this->assertTrue($this->readProperty($job, 'isMediaSkipped'));
        $this->assertSame($data, $media->getData());
    }

    public function testStaleEntityMarkedByAnotherProcessIsNotReverted(): void
    {
        $media = $this->prepareMedia('mov');
        $files = $this->listFiles();
        $marked = $media->getData();
        $marked['derivative_original'] = ['action' => 'replace', 'folder' => 'mp4', 'date' => '2026-11-25 10:00:00'];

        // The refresh loads the state saved by the other process.
        $entityManager = $this->createMock(\Doctrine\ORM\EntityManager::class);
        $entityManager->method('contains')->willReturn(true);
        $entityManager->expects($this->once())->method('refresh')
            ->willReturnCallback(function (Media $media) use ($marked): void {
                $media->setData($marked);
            });
        $entityManager->expects($this->never())->method('flush');

        $job = $this->createJob('delete', true);
        $job->set(['entityManager' => $entityManager]);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->assertFalse($this->invoke($job, 'derivateMedia', [$media]));

        $this->assertSame($files, $this->listFiles());
        $this->assertSame($marked, $media->getData());
        $this->assertLogged('already processed after derivation');
    }

    public function testNoActionWhenDurationDiffers(): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob('delete');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 95.0]);

        $this->processOriginal($job, $media);

        $this->assertOriginalKept($media);
    }

    public function testNoActionWhenDurationUnknown(): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob('replace');
        $this->setDurations($job, null, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertOriginalKept($media);
        $this->assertFileExists($this->derivativePath('mp4'));
        $this->assertLogged('duration of the original file cannot be determined');

        // Unknown duration of a derivative.
        $this->setDurations($job, 100.0, ['mp4' => 100.0]);
        $this->processOriginal($job, $media);
        $this->assertOriginalKept($media);
    }

    /**
     * A derivative without the video track (-vn) keeps the container type.
     *
     * @dataProvider provideActions
     */
    public function testNoActionWhenTrackMissing(string $action): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob($action);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);
        $job->streams = [$this->derivativePath('webm') => ['audio']];

        $this->processOriginal($job, $media);

        $this->assertOriginalKept($media);
        $this->assertFileExists($this->derivativePath('mp4'));
    }

    public function testNoActionWhenTracksUnknown(): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob('delete');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);
        $job->streams = [$this->originalPath('mov') => null];

        $this->processOriginal($job, $media);

        $this->assertOriginalKept($media);
        $this->assertLogged('tracks of the original file cannot be determined');

        // Unknown tracks of a derivative.
        $job->streams = [$this->derivativePath('mp4') => null];
        $this->processOriginal($job, $media);
        $this->assertOriginalKept($media);
    }

    public function testMediaStreamsSkipsAttachedPictures(): void
    {
        $job = $this->createJob('keep');
        $cli = $this->createMock(\Omeka\Stdlib\Cli::class);
        $cli->method('execute')->willReturnOnConsecutiveCalls(
            "video,0\naudio,0\nvideo,1\n",
            "audio,0\nvideo,1\n",
            false
        );
        $job->set(['cli' => $cli, 'ffprobePath' => '/usr/bin/ffprobe']);

        $this->assertSame(['audio', 'video'], $job->callMediaStreams('/tmp/a.mp4'));
        $this->assertSame(['audio'], $job->callMediaStreams('/tmp/a.mp3'));
        $this->assertNull($job->callMediaStreams('/tmp/a.ogg'));
    }

    public function testNoActionWhenDerivativeMissingOrEmpty(): void
    {
        $media = $this->prepareMedia('mov');
        $job = $this->createJob('delete');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        unlink($this->derivativePath('webm'));
        $this->processOriginal($job, $media);
        $this->assertOriginalKept($media);
        $this->assertLogged('derivative file is missing or invalid');

        touch($this->derivativePath('webm'));
        $this->processOriginal($job, $media);
        $this->assertOriginalKept($media);
    }

    public function testNoActionWhenDerivativeNotRecorded(): void
    {
        $media = $this->prepareMedia('mov');
        $data = $media->getData();
        unset($data['derivative']['webm']);
        $media->setData($data);
        $job = $this->createJob('delete');
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->processOriginal($job, $media);

        $this->assertOriginalKept($media);
    }

    public function testDerivateMediaAppliesActionWhenAllDerivativesCreated(): void
    {
        $media = $this->prepareMedia('mov', false);
        $job = $this->createJob('replace', true);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->assertTrue($this->invoke($job, 'derivateMedia', [$media]));

        $this->assertFileExists($this->originalPath('mp4'));
        $this->assertFileDoesNotExist($this->originalPath('mov'));
        $this->assertSame('replace', $media->getData()['derivative_original']['action']);
        $otherProcess = new FileLock($this->basePath . '/.locks');
        $this->assertTrue($otherProcess->acquire($this->lockPath()), 'The lock should be released.');
        $otherProcess->release($this->lockPath());
    }

    public function testDerivateMediaKeepsOriginalWhenOneDerivativeFails(): void
    {
        $media = $this->prepareMedia('mov', false);
        $job = $this->createJob('delete', true, ['webm']);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->assertTrue($this->invoke($job, 'derivateMedia', [$media]));

        $this->assertFileExists($this->derivativePath('mp4'));
        $this->assertOriginalKept($media);
    }

    public function testDigitalObjectIgnored(): void
    {
        $this->prepareMedia('mov', false);
        $resource = $this->createDigitalObject();
        $original = file_get_contents($this->originalPath('mov'));
        $job = $this->createJob('replace', true);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->assertTrue($this->invoke($job, 'derivateMedia', [$resource]));

        $this->assertSame($original, file_get_contents($this->originalPath('mov')));
        $this->assertFileDoesNotExist($this->originalPath('mp4'));
        $this->assertFileExists($this->derivativePath('mp4'));
        $this->assertTrue($resource->hasOriginal());
        $this->assertArrayNotHasKey('derivative_original', $resource->getData());
        $this->assertNotLogged(self::NOTICE);
    }

    public function testMarkedMediaSkipped(): void
    {
        $media = $this->prepareMedia('mp4');
        $data = $media->getData();
        $data['derivative_original'] = ['action' => 'delete', 'folder' => null, 'date' => '2026-11-25 10:00:00'];
        $media->setData($data);
        $media->setHasOriginal(false);
        unlink($this->originalPath('mp4'));
        $files = $this->listFiles();
        $job = $this->createJob('delete', true);
        $this->setDurations($job, 100.0, ['mp4' => 100.0, 'webm' => 100.0]);

        $this->assertFalse($this->invoke($job, 'derivateMedia', [$media]));

        $this->assertSame($files, $this->listFiles());
        $this->assertSame($data, $media->getData());
        $this->assertNotLogged('original file does not exist');
        $this->assertLogged('already processed after derivation');
    }

    protected function assertOriginalKept(Media $media): void
    {
        $this->assertFileExists($this->originalPath('mov'));
        $this->assertTrue($media->hasOriginal());
        $this->assertSame('mov', $media->getExtension());
        $this->assertArrayNotHasKey('derivative_original', $media->getData());
        $this->assertNotLogged(self::NOTICE);
    }

    protected function assertLogged(string $fragment): void
    {
        $this->assertTrue($this->isLogged($fragment), sprintf('Message "%s" not logged.', $fragment));
    }

    protected function assertNotLogged(string $fragment): void
    {
        $this->assertFalse($this->isLogged($fragment), sprintf('Message "%s" logged.', $fragment));
    }

    protected function assertLoggedContext(string $fragment, array $context): void
    {
        foreach ($this->writer->events as $event) {
            if (strpos((string) $event['message'], $fragment) !== false) {
                $this->assertSame($context, array_intersect_key($event['extra'], $context));
                return;
            }
        }
        $this->fail(sprintf('Message "%s" not logged.', $fragment));
    }

    protected function isLogged(string $fragment): bool
    {
        foreach ($this->writer->events as $event) {
            if (strpos((string) $event['message'], $fragment) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Create the original file and, if wanted, the derivatives mp4 and webm.
     */
    protected function prepareMedia(string $extension, bool $withDerivatives = true): Media
    {
        $originalContent = $extension === 'mp4'
            ? $this->fakeContent('mp4') . 'original'
            : $this->fakeContent('mov');
        file_put_contents($this->originalPath($extension), $originalContent);

        $data = ['derivative' => []];
        if ($withDerivatives) {
            foreach (['mp4', 'webm'] as $folder) {
                mkdir($this->basePath . '/' . $folder, 0755, true);
                file_put_contents($this->derivativePath($folder), $this->fakeContent($folder));
                $data['derivative'][$folder] = [
                    'filename' => self::STORAGE_ID . '.' . $folder,
                    'type' => 'video/' . $folder,
                ];
            }
        }

        $media = new Media();
        $media->setRenderer('file');
        $media->setStorageId(self::STORAGE_ID);
        $media->setExtension($extension);
        $media->setMediaType($extension === 'mp4' ? 'video/mp4' : 'video/quicktime');
        $media->setHasOriginal(true);
        $media->setSha256(hash('sha256', $originalContent));
        $media->setSize(strlen($originalContent));
        $media->setData($data);
        return $media;
    }

    /**
     * Create a resource with the api of a digital object (module not loaded).
     */
    protected function createDigitalObject(): Resource
    {
        return new class(self::STORAGE_ID) extends Resource {
            protected $data = [];
            protected $storageId;

            public function __construct(string $storageId)
            {
                parent::__construct();
                $this->storageId = $storageId;
            }

            public function getResourceName()
            {
                return 'digital_objects';
            }

            public function getMediaType()
            {
                return 'video/quicktime';
            }

            public function getStorageId()
            {
                return $this->storageId;
            }

            public function getFilename(): ?string
            {
                return $this->storageId . '.mov';
            }

            public function hasOriginal(): bool
            {
                return true;
            }

            public function getData()
            {
                return $this->data;
            }

            public function setData($data): self
            {
                $this->data = $data;
                return $this;
            }
        };
    }

    /**
     * Build a job with properties set as initialize() would do.
     *
     * The cli writes a fake derivative instead of running ffmpeg, except for
     * the folders listed as failing.
     */
    protected function createJob(string $action, bool $withCli = false, array $failingFolders = []): DerivativeMediaFile
    {
        $services = $this->getServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');

        $jobEntity = new \Omeka\Entity\Job();
        $jobEntity->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $jobEntity->setClass(DerivativeMediaFile::class);
        $jobEntity->setArgs([]);
        $jobEntity->setOwner($services->get('Omeka\AuthenticationService')->getIdentity());
        $entityManager->persist($jobEntity);
        $entityManager->flush();
        $this->createdJobs[] = $jobEntity->getId();

        $logger = new Logger();
        $this->writer = new MockWriter();
        $logger->addWriter($this->writer);

        $job = new class($jobEntity, $services) extends DerivativeMediaFile {
            public array $durations = [];

            public bool $failVerification = false;

            protected function isSameFile(string $filepath, string $sha256, int $size): bool
            {
                return !$this->failVerification && parent::isSameFile($filepath, $sha256, $size);
            }

            public function set(array $properties): void
            {
                foreach ($properties as $name => $value) {
                    $this->$name = $value;
                }
            }

            protected function mediaDuration(string $filepath): ?float
            {
                return $this->durations[$filepath] ?? null;
            }

            public array $streams = [];

            protected function mediaStreams(string $filepath): ?array
            {
                return array_key_exists($filepath, $this->streams)
                    ? $this->streams[$filepath]
                    : ['audio', 'video'];
            }

            public function callMediaStreams(string $filepath): ?array
            {
                return parent::mediaStreams($filepath);
            }
        };

        $properties = [
            'logger' => $logger,
            'basePath' => $this->basePath,
            'store' => new \Omeka\File\Store\Local($this->basePath, 'http://localhost/files', $logger),
            'tempFileFactory' => $services->get('Omeka\File\TempFileFactory'),
            'entityManager' => $this->createMock(\Doctrine\ORM\EntityManager::class),
            'hasFfmpeg' => true,
            'converters' => [
                'video' => [
                    'mp4/{filename}.mp4' => '-c copy',
                    'webm/{filename}.webm' => '-c copy',
                ],
            ],
            'originalActions' => ['audio' => $action, 'video' => $action],
        ];

        if ($withCli) {
            $cli = $this->createMock(\Omeka\Stdlib\Cli::class);
            $cli->method('execute')->willReturnCallback(function (string $command) use ($failingFolders) {
                if (!preg_match("~'([^']+)'$~", $command, $matches)) {
                    return false;
                }
                $extension = pathinfo($matches[1], PATHINFO_EXTENSION);
                if (in_array($extension, $failingFolders, true)) {
                    touch($matches[1]);
                    return false;
                }
                file_put_contents($matches[1], $this->fakeContent($extension));
                return '';
            });
            $properties['cli'] = $cli;
        }

        $job->set($properties);
        return $job;
    }

    protected function createFailingEntityManager(): \Doctrine\ORM\EntityManager
    {
        $entityManager = $this->createMock(\Doctrine\ORM\EntityManager::class);
        $entityManager->method('flush')->willThrowException(new \RuntimeException('flush failed'));
        return $entityManager;
    }

    protected function setDurations(DerivativeMediaFile $job, ?float $source, array $derivatives): void
    {
        $durations = [];
        if ($source !== null) {
            foreach (['mov', 'mp4'] as $extension) {
                $durations[$this->originalPath($extension)] = $source;
            }
        }
        foreach ($derivatives as $folder => $duration) {
            $durations[$this->derivativePath($folder)] = $duration;
        }
        $job->durations = $durations;
    }

    protected function processOriginal(DerivativeMediaFile $job, Media $media): void
    {
        $this->invoke($job, 'processOriginal', [$media, 'video']);
    }

    protected function invoke(object $object, string $method, array $args)
    {
        $reflection = new \ReflectionMethod($object, $method);
        $reflection->setAccessible(true);
        return $reflection->invokeArgs($object, $args);
    }

    /**
     * Minimal headers recognized by finfo.
     */
    protected function fakeContent(string $extension): string
    {
        $headers = [
            'mp4' => "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2",
            'mov' => "\x00\x00\x00\x14ftypqt  \x00\x00\x02\x00qt  ",
            'mp3' => "ID3\x03\x00\x00\x00\x00\x00\x00\xFF\xFB\x90\x00",
            'webm' => "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02",
        ];
        return $headers[$extension] . str_repeat("\x00", 64) . $extension;
    }

    protected function originalPath(string $extension): string
    {
        return $this->basePath . '/original/' . self::STORAGE_ID . '.' . $extension;
    }

    protected function lockPath(): string
    {
        return $this->basePath . '/original/' . self::STORAGE_ID;
    }

    protected function derivativePath(string $folder): string
    {
        return $this->basePath . '/' . $folder . '/' . self::STORAGE_ID . '.' . $folder;
    }

    protected function listFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->basePath, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!FileLock::isTempOrLockFile($file->getPathname())) {
                $files[$file->getPathname()] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    protected function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }

    protected function readProperty(object $object, string $name)
    {
        $property = new \ReflectionProperty($object, $name);
        $property->setAccessible(true);
        return $property->getValue($object);
    }
}
