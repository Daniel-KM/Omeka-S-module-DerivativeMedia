<?php declare(strict_types=1);

namespace DerivativeMediaTest\Media;

use CommonTest\AbstractHttpControllerTestCase;
use DerivativeMedia\Media\FileRenderer\AudioRenderer;
use DerivativeMedia\Media\FileRenderer\VideoRenderer;
use DerivativeMediaTest\DerivativeMediaTestTrait;
use Omeka\Api\Representation\MediaRepresentation;

/**
 * Tests for the sources of the audio and video renderers.
 */
class FileRendererTest extends AbstractHttpControllerTestCase
{
    use DerivativeMediaTestTrait;

    protected const ORIGINAL_URL = 'http://localhost/files/original/abc.mp4';

    protected array $previousSettings = [];

    public function tearDown(): void
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        foreach ($this->previousSettings as $name => $value) {
            $settings->set($name, $value);
        }
        parent::tearDown();
    }

    /**
     * @dataProvider provideRenderers
     */
    public function testReplaceOutputsOriginalFirstWithoutAppendOption(string $class, string $type): void
    {
        $this->setAppendOriginal($type, false);
        $data = [
            'derivative' => ['webm' => ['filename' => 'abc.webm', 'type' => $type . '/webm']],
            'derivative_original' => ['action' => 'replace', 'folder' => 'mp4', 'date' => '2026-11-25 10:00:00'],
        ];

        $html = $this->render($class, $this->createMedia(true, $data));

        $originalPosition = strpos($html, '<source src="' . self::ORIGINAL_URL . '"');
        $this->assertNotFalse($originalPosition);
        $this->assertGreaterThan($originalPosition, strpos($html, 'webm/abc.webm'));
        $this->assertSame(1, substr_count($html, '<source src="' . self::ORIGINAL_URL . '"'));
        $this->assertStringContainsString('href="' . self::ORIGINAL_URL . '"', $html);
    }

    /**
     * @dataProvider provideRenderers
     */
    public function testDeleteOutputsNoEmptySourceWithAppendOption(string $class, string $type): void
    {
        $this->setAppendOriginal($type, true);
        $data = [
            'derivative' => [
                'mp4' => ['filename' => 'abc.mp4', 'type' => $type . '/mp4'],
                'webm' => ['filename' => 'abc.webm', 'type' => $type . '/webm'],
            ],
            'derivative_original' => ['action' => 'delete', 'folder' => null, 'date' => '2026-11-25 10:00:00'],
        ];

        $html = $this->render($class, $this->createMedia(false, $data));

        $this->assertSame(2, substr_count($html, '<source '));
        $this->assertStringNotContainsString('src=""', $html);
        $this->assertStringNotContainsString('href=""', $html);
        $this->assertStringNotContainsString('/original/', $html);
        $this->assertMatchesRegularExpression('~href="[^"]+/files/mp4/abc\.mp4"~', $html);
    }

    /**
     * @dataProvider provideRenderers
     */
    public function testDerivativesWithoutAppendOptionSkipOriginal(string $class, string $type): void
    {
        $this->setAppendOriginal($type, false);
        $data = ['derivative' => ['webm' => ['filename' => 'abc.webm', 'type' => $type . '/webm']]];

        $html = $this->render($class, $this->createMedia(true, $data));

        $this->assertSame(1, substr_count($html, '<source '));
        $this->assertStringNotContainsString('<source src="' . self::ORIGINAL_URL . '"', $html);
        $this->assertStringContainsString('href="' . self::ORIGINAL_URL . '"', $html);
    }

    /**
     * The WebVTT files of the item are added as subtitles of the video, with
     * the language from the metadata or from the filename.
     */
    public function testVideoTracks(): void
    {
        $video = $this->createMedia(true, []);
        $subtitleFilename = $this->createSubtitle('text/vtt', 'BUAVI250019_fr.vtt', '', 'http://localhost/files/original/fr.vtt');
        $subtitleValue = $this->createSubtitle('text/vtt', 'subtitles.vtt', 'en', 'http://localhost/files/original/en.vtt');
        $item = $this->createMock(\Omeka\Api\Representation\ItemRepresentation::class);
        $item->method('media')->willReturn([$video, $subtitleFilename, $subtitleValue]);
        $video->method('item')->willReturn($item);

        $html = $this->render(VideoRenderer::class, $video);

        $this->assertSame(2, substr_count($html, '<track '));
        $this->assertMatchesRegularExpression('~<track kind="subtitles" src="http://localhost/files/original/fr\.vtt" srclang="fr" label="[^"]+"~', $html);
        $this->assertMatchesRegularExpression('~<track kind="subtitles" src="http://localhost/files/original/en\.vtt" srclang="en" label="[^"]+"~', $html);
    }

    /**
     * A SubRip file, not supported by the browsers, is converted into WebVTT.
     */
    public function testSubRipIsConvertedIntoWebVtt(): void
    {
        $basePath = sys_get_temp_dir() . '/derivativemedia_test_' . bin2hex(random_bytes(4));
        mkdir($basePath . '/original', 0775, true);
        file_put_contents($basePath . '/original/de.srt', "\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:02,500\r\nHallo\r\n");
        $store = new \Omeka\File\Store\Local($basePath, 'http://localhost/files', new \Laminas\Log\Logger(['writers' => [['name' => 'noop']]]));
        $locator = new \Laminas\ServiceManager\ServiceManager(['services' => ['Omeka\File\Store' => $store]]);

        $video = $this->createMedia(true, []);
        $subrip = $this->createSubtitle('application/x-subrip', 'video_de.srt', '', 'http://localhost/files/original/de.srt');
        $subrip->method('filename')->willReturn('de.srt');
        $subrip->method('getServiceLocator')->willReturn($locator);
        $item = $this->createMock(\Omeka\Api\Representation\ItemRepresentation::class);
        $item->method('media')->willReturn([$video, $subrip]);
        $video->method('item')->willReturn($item);

        try {
            $html = $this->render(VideoRenderer::class, $video);
        } finally {
            unlink($basePath . '/original/de.srt');
            rmdir($basePath . '/original');
            rmdir($basePath);
        }

        $this->assertMatchesRegularExpression('~<track kind="subtitles" src="data:text/vtt;charset=utf-8;base64,([^"]+)" srclang="de"~', $html);
        preg_match('~base64,([^"]+)"~', $html, $matches);
        $this->assertSame("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.500\nHallo\n", base64_decode($matches[1]));
    }

    public function testVideoWithoutItemHasNoTrack(): void
    {
        $html = $this->render(VideoRenderer::class, $this->createMedia(true, []));
        $this->assertStringNotContainsString('<track', $html);
    }

    protected function createSubtitle(string $mediaType, string $source, string $language, string $url): MediaRepresentation
    {
        $subtitle = $this->createMock(MediaRepresentation::class);
        $subtitle->method('mediaType')->willReturn($mediaType);
        $subtitle->method('hasOriginal')->willReturn(true);
        $subtitle->method('originalUrl')->willReturn($url);
        $subtitle->method('source')->willReturn($source);
        $subtitle->method('displayTitle')->willReturn($source);
        $subtitle->method('value')->willReturn($language === '' ? null : $language);
        return $subtitle;
    }

    public function provideRenderers(): array
    {
        return [
            'video' => [VideoRenderer::class, 'video'],
            'audio' => [AudioRenderer::class, 'audio'],
        ];
    }

    protected function setAppendOriginal(string $type, bool $value): void
    {
        $name = 'derivativemedia_append_original_' . $type;
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        if (!array_key_exists($name, $this->previousSettings)) {
            $this->previousSettings[$name] = $settings->get($name);
        }
        $settings->set($name, $value);
    }

    protected function createMedia(bool $hasOriginal, array $data): MediaRepresentation
    {
        $media = $this->createMock(MediaRepresentation::class);
        $media->method('hasOriginal')->willReturn($hasOriginal);
        $media->method('originalUrl')->willReturn($hasOriginal ? self::ORIGINAL_URL : null);
        $media->method('mediaData')->willReturn($data);
        $media->method('mediaType')->willReturn('video/mp4');
        $media->method('filename')->willReturn('abc.mp4');
        $media->method('displayTitle')->willReturn('Title');
        return $media;
    }

    protected function render(string $class, MediaRepresentation $media): string
    {
        /** @var \Laminas\View\Renderer\PhpRenderer $view */
        $view = $this->getServiceLocator()->get('ViewRenderer');
        $view->plugin('serverUrl')->setHost('localhost')->setScheme('http');
        $view->plugin('basePath')->setBasePath('');
        // Urls are escaped as attributes.
        return html_entity_decode((new $class())->render($view, $media), ENT_QUOTES | ENT_HTML5);
    }
}
