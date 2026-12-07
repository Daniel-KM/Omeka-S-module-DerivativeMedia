<?php declare(strict_types=1);

namespace DerivativeMediaTest;

use CommonTest\AbstractHttpControllerTestCase;
use Laminas\EventManager\Event;
use Omeka\Entity\Media;

/**
 * Tests for the removal of the derivatives with the media.
 */
class DeleteMediaTest extends AbstractHttpControllerTestCase
{
    use DerivativeMediaTestTrait;

    protected const STORAGE_ID = 'fedcba9876543210fedcba9876543210fedcba98';

    protected string $basePath;

    protected $originalStore;

    public function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/derivativemedia_delete_' . bin2hex(random_bytes(6));
        // The store requires an existing base path.
        mkdir($this->basePath, 0755);
        $services = $this->getServiceLocator();
        $this->originalStore = $services->get('Omeka\File\Store');
        $services->setAllowOverride(true);
        $services->setService('Omeka\File\Store', new \Omeka\File\Store\Local(
            $this->basePath, 'http://localhost/files', $services->get('Omeka\Logger')
        ));
    }

    public function tearDown(): void
    {
        $services = $this->getServiceLocator();
        $services->setService('Omeka\File\Store', $this->originalStore);
        $services->setAllowOverride(false);
        foreach (glob($this->basePath . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->basePath . '/*') ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir($this->basePath);
        parent::tearDown();
    }

    /**
     * @dataProvider provideHasOriginal
     */
    public function testDeleteMediaRemovesDerivatives(bool $hasOriginal): void
    {
        $data = ['derivative' => []];
        foreach (['mp4', 'webm'] as $folder) {
            mkdir($this->basePath . '/' . $folder, 0755, true);
            file_put_contents($this->derivativePath($folder), $folder);
            $data['derivative'][$folder] = ['filename' => self::STORAGE_ID . '.' . $folder, 'type' => 'video/' . $folder];
        }
        if (!$hasOriginal) {
            $data['derivative_original'] = ['action' => 'delete', 'folder' => null, 'date' => '2026-11-25 10:00:00'];
        }

        $media = new Media();
        $media->setRenderer('file');
        $media->setStorageId(self::STORAGE_ID);
        $media->setExtension('mov');
        $media->setMediaType('video/quicktime');
        $media->setHasOriginal($hasOriginal);
        $media->setData($data);

        $module = $this->getServiceLocator()->get('ModuleManager')->getModule('DerivativeMedia');
        $module->afterDeleteMedia(new Event('entity.remove.post', $media));

        $this->assertFileDoesNotExist($this->derivativePath('mp4'));
        $this->assertFileDoesNotExist($this->derivativePath('webm'));
    }

    public function provideHasOriginal(): array
    {
        return [
            'original deleted' => [false],
            'original kept' => [true],
        ];
    }

    protected function derivativePath(string $folder): string
    {
        return $this->basePath . '/' . $folder . '/' . self::STORAGE_ID . '.' . $folder;
    }
}
