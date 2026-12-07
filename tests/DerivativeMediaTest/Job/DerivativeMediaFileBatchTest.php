<?php declare(strict_types=1);

namespace DerivativeMediaTest\Job;

use CommonTest\AbstractHttpControllerTestCase;
use DerivativeMedia\Job\DerivativeMediaFile;
use DerivativeMediaTest\DerivativeMediaTestTrait;
use Laminas\Log\Logger;
use Laminas\Log\Writer\Mock as MockWriter;
use Omeka\Entity\Resource;

/**
 * Tests for the pagination of the bulk job when originals leave the result.
 *
 * The derivation is replaced by a removal of the flag "has original", as the
 * action "delete" does.
 */
class DerivativeMediaFileBatchTest extends AbstractHttpControllerTestCase
{
    use DerivativeMediaTestTrait;

    protected array $mediaIds = [];

    protected ?int $jobId = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->loginAdmin();
    }

    public function tearDown(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($this->mediaIds) {
            // No file to remove with the media.
            $connection->executeStatement(
                'UPDATE media SET has_original = 0, storage_id = NULL WHERE id IN (?)',
                [$this->mediaIds],
                [\Doctrine\DBAL\Connection::PARAM_INT_ARRAY]
            );
        }
        if ($this->jobId) {
            $connection->executeStatement('DELETE FROM job WHERE id = ?', [$this->jobId]);
        }
        $this->getEntityManager()->clear();
        $this->loginAdmin();
        $this->cleanupResources();
        parent::tearDown();
    }

    public function testDeleteProcessesAllMediasAcrossBatches(): void
    {
        $this->prepareMedias(6);
        $marked = $this->mediaIds[2];
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE media SET data = ? WHERE id = ?',
            [json_encode(['derivative_original' => ['action' => 'replace', 'folder' => 'mp4', 'date' => '2026-11-25 10:00:00']]), $marked]
        );

        [$job, $writer] = $this->createJob();
        $job->perform();

        $expected = array_values(array_diff($this->mediaIds, [$marked]));
        $this->assertSame($expected, $job->processed);

        $end = null;
        foreach ($writer->events as $event) {
            if (strpos($event['message'], 'End of the creation of derivative files') === 0) {
                $end = $event['extra'];
            }
        }
        $this->assertNotNull($end);
        $this->assertSame(5, $end['count']);
        $this->assertSame(6, $end['total']);
        $this->assertSame(1, $end['skipped']);
        $this->assertSame(5, $end['succeed']);
        $this->assertSame(0, $end['failed']);
    }

    protected function prepareMedias(int $total): void
    {
        for ($i = 0; $i < $total; ++$i) {
            $item = $this->api()->create('items', [
                'o:media' => [['o:ingester' => 'html', 'html' => '<p>Media</p>']],
            ])->getContent();
            $this->createdResources[] = ['type' => 'items', 'id' => $item->id()];
            $this->mediaIds[] = $item->primaryMedia()->id();
        }
        sort($this->mediaIds);
        $connection = $this->getEntityManager()->getConnection();
        foreach ($this->mediaIds as $mediaId) {
            $connection->executeStatement(
                'UPDATE media SET renderer = ?, media_type = ?, extension = ?, has_original = 1, storage_id = ?, data = NULL WHERE id = ?',
                ['file', 'video/mp4', 'mp4', 'derivativemedia_test_' . bin2hex(random_bytes(8)), $mediaId]
            );
        }
        $this->getEntityManager()->clear();
    }

    protected function createJob(): array
    {
        $services = $this->getServiceLocator();
        $entityManager = $services->get('Omeka\EntityManager');

        $jobEntity = new \Omeka\Entity\Job();
        $jobEntity->setStatus(\Omeka\Entity\Job::STATUS_IN_PROGRESS);
        $jobEntity->setClass(DerivativeMediaFile::class);
        $jobEntity->setArgs(['media_ids' => implode(' ', $this->mediaIds)]);
        $jobEntity->setOwner($entityManager->getReference(
            \Omeka\Entity\User::class,
            $services->get('Omeka\AuthenticationService')->getIdentity()->getId()
        ));
        $entityManager->persist($jobEntity);
        $entityManager->flush();
        $this->jobId = $jobEntity->getId();

        $writer = new MockWriter();
        $logger = new Logger();
        $logger->addWriter($writer);

        $job = new class($jobEntity, $services) extends DerivativeMediaFile {
            const SQL_LIMIT = 2;

            public array $processed = [];

            public Logger $testLogger;

            protected function initialize()
            {
                $this->logger = $this->testLogger;
                $this->entityManager = $this->getServiceLocator()->get('Omeka\EntityManager');
                return true;
            }

            protected function derivateMedia(Resource $media): bool
            {
                $this->processed[] = $media->getId();
                $media->setHasOriginal(false);
                $this->entityManager->flush();
                return true;
            }
        };
        $job->testLogger = $logger;

        return [$job, $writer];
    }
}
