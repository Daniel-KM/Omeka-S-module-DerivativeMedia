<?php declare(strict_types=1);

namespace DerivativeMedia\Media\FileRenderer;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Media\FileRenderer\RendererInterface;

/**
 * @see \Omeka\Media\FileRenderer\VideoRenderer
 */
class VideoRenderer implements RendererInterface
{
    const DEFAULT_OPTIONS = [
        'controls' => true,
    ];

    public function render(
        PhpRenderer $view,
        MediaRepresentation $media,
        array $options = []
    ) {
        $options = array_merge(self::DEFAULT_OPTIONS, $options);

        // Use a format compatible with html5 and xhtml.
        $escapeAttr = $view->plugin('escapeHtmlAttr');

        $sources = '';
        $source = '<source src="%s" type="%s"/>' . "\n";
        $originalUrl = $media->hasOriginal() ? $media->originalUrl() : null;
        $downloadUrl = $originalUrl;
        $downloadName = $media->filename();

        $data = $media->mediaData();
        $derivatives = empty($data['derivative']) ? [] : $data['derivative'];
        if ($derivatives) {
            $basePath = $view->serverUrl($view->basePath('/files'));
            foreach ($derivatives as $folder => $derivative) {
                $url = $basePath . '/' . $folder . '/' . $derivative['filename'];
                $sources .= sprintf($source,
                    $escapeAttr($url),
                    empty($derivative['type']) ? '' : $derivative['type']
                );
                if (!$downloadUrl) {
                    $downloadUrl = $url;
                    $downloadName = $derivative['filename'];
                }
            }
        }

        // After a replace, the original is the first configured derivative.
        if ($originalUrl) {
            $originalSource = sprintf($source, $escapeAttr($originalUrl), $media->mediaType());
            if (($data['derivative_original']['action'] ?? null) === 'replace') {
                $sources = $originalSource . $sources;
            } elseif (!$derivatives || $view->setting('derivativemedia_append_original_video', false)) {
                $sources .= $originalSource;
            }
        }

        $attrs = ' title="' . $escapeAttr($media->displayTitle()) . '"';

        if (isset($options['width'])) {
            $attrs .= sprintf(' width="%s"', (int) $options['width']);
        }
        if (isset($options['height'])) {
            $attrs .= sprintf(' height="%s"', (int) $options['height']);
        }
        if (isset($options['poster'])) {
            $attrs .= sprintf(' poster="%s"', $escapeAttr($options['poster']));
        }
        if (!empty($options['autoplay'])) {
            $attrs .= ' autoplay="autoplay"';
        }
        if (!empty($options['controls'])) {
            $attrs .= ' controls="controls"';
        }
        if (!empty($options['loop'])) {
            $attrs .= ' loop="loop"';
        }
        if (!empty($options['muted'])) {
            $attrs .= ' muted="muted"';
        }
        if (isset($options['class']) && $options['class']) {
            $attrs .= sprintf(' class="%s"', $escapeAttr($options['class']));
        }
        if (isset($options['preload']) && $options['preload']) {
            $attrs .= sprintf(' preload="%s"', $escapeAttr($options['preload']));
        }

        return sprintf('<video%s>
    %s
    %s
</video>',
            $attrs,
            $sources,
            $downloadUrl
                ? sprintf(
                    $view->translate('Your browser does not support HTML5 video, but you can download it: %s.'), // @translate
                    $view->hyperlink($downloadName, $downloadUrl)
                )
                : ''
        );
    }
}
