<?php declare(strict_types=1);

namespace DerivativeMedia\Form;

use Common\Form\Element as CommonElement;
use Laminas\Form\Element;
use Laminas\Form\Fieldset;
use Omeka\Form\Element as OmekaElement;

class SettingsFieldset extends Fieldset
{
    /**
     * @var string
     */
    protected $label = 'Derivative Media'; // @translate

    protected $elementGroups = [
        'derivative_media' => 'Derivative Media', // @translate
    ];

    public function init(): void
    {
        $this
            ->setAttribute('id', 'derivative-media')
            ->setOption('element_groups', $this->elementGroups)
            ->add([
                'name' => 'derivativemedia_enable',
                'type' => CommonElement\OptionalMultiCheckbox::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Formats to convert', // @translate
                    'value_options' => [
                        'image' => 'Image', // @translate
                        'audio' => 'Audio', // @translate
                        'video' => 'Video', // @translate
                        'pdf_media' => 'Pdf', // @translate
                        'zip' => 'Zip item files', // @translate
                        'zipm' => 'Zip item image/audio/video files', // @translate
                        'zipo' => 'Zip item other files', // @translate
                        // Pdf are done from single pdf files too.
                        'pdf' => 'Pdf from images files', // @translate
                        'txt' => 'Single text file from by-page txt files', // @translate
                        'text' => 'Single text file from property "extracted text"', // @translate
                        'alto' => 'Single xml Alto from by-page xml Alto (standard ocr format, require Iiif Search)', // @translate
                        'iiif-2' => 'Iiif manifest (version 2, require Iiif Server)', // @translate
                        'iiif-3' => 'Iiif manifest (version 3, require Iiif Server)', // @translate
                        'pdf2xml' => 'Text as xml from a single pdf, mainly for Iiif Search', // @translate
                        'tsv' => 'Tsv index, ordered words (full, require Iiif Search)', // @translate
                        'tsv-by-word' => 'Tsv index, grouped by word (small/fast, require Iiif Search)', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'derivativemedia_enable',
                ],
            ])
            ->add([
                'name' => 'derivativemedia_update',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Create or update derivative files on individual save (not batch process)', // @translate
                    'info' => 'Quick processes can be done during a web request (30 seconds); heavy processes are audio, video, pdf and zip with many big files and require a background job. Audio and video processes are never reprocessed, since the original cannot change.', // @translate
                    // Note: derivative currently building may not be up-to-date!
                    'value_options' => [
                        'no' => 'No (may need manual process)', // @translate
                        'existing_live' => 'Update only existing derivative files (quick processes only)', // @translate
                        'existing' => 'Update only existing derivative files', // @translate
                        'all_live' => 'Create and update all quick derivatives', // @translate
                        'all' => 'Create and update all derivatives (take care of disk space and server overload)', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'derivativemedia_update',
                ],
            ])
            ->add([
                'name' => 'derivativemedia_max_size_live',
                'type' => Element\Number::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Max total media size in megabytes to prepare a derivative file live', // @translate
                ],
                'attributes' => [
                    'id' => 'derivativemedia_max_size_live',
                ],
            ])

            ->add([
                'name' => 'derivativemedia_converters_image',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Image converters', // @translate
                    'info' => 'Each converter is one row with a filepath pattern, a "=", and the ImageMagick convert command (without file).', // @translate
                    'documentation' => 'https://gitlab.com/Daniel-KM/Omeka-S-module-DerivativeMedia#usage',
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'derivativemedia_converters_image',
                    'rows' => 5,
                ],
            ])
            ->add([
                'name' => 'derivativemedia_append_original_image',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Append original image', // @translate
                ],
                'attributes' => [
                    'id' => 'derivativemedia_append_original_image',
                ],
            ])
            ->add([
                'name' => 'derivativemedia_converters_audio',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Audio converters', // @translate
                    'info' => 'Each converter is one row with a filepath pattern, a "=", and the ffmpeg command (without file). The order matters when the original is replaced or deleted (see below).', // @translate
                    'documentation' => 'https://gitlab.com/Daniel-KM/Omeka-S-module-DerivativeMedia#usage',
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'derivativemedia_converters_audio',
                    'rows' => 5,
                ],
            ])
            ->add([
                'name' => 'derivativemedia_append_original_audio',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Append original audio', // @translate
                ],
                'attributes' => [
                    'id' => 'derivativemedia_append_original_audio',
                ],
            ])
            ->add([
                'name' => 'derivativemedia_original_audio',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Original audio after derivation', // @translate
                    'info' => 'The order of the audio converters matters. Replace: the derivative of the first converter becomes the original, so put the best quality one first (mp3 in the default list). Delete: the derivatives become the only files and the first one is used for the download link. Applied only when all derivatives are created and checked (size, duration, media type and tracks). The thumbnails and the source name are kept. Irreversible: the derivatives cannot be recreated from the source.', // @translate
                    'value_options' => [
                        'keep' => 'Keep', // @translate
                        'replace' => 'Replace by the derivative of the first converter', // @translate
                        'delete' => 'Delete', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'derivativemedia_original_audio',
                ],
            ])

            ->add([
                'name' => 'derivativemedia_converters_video',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Video converters', // @translate
                    'info' => 'Each converter is one row with a filepath pattern, a "=", and the ffmpeg command (without file). The order matters when the original is replaced or deleted (see below).', // @translate
                    'documentation' => 'https://gitlab.com/Daniel-KM/Omeka-S-module-DerivativeMedia',
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'derivativemedia_converters_video',
                    'rows' => 5,
                ],
            ])
            ->add([
                'name' => 'derivativemedia_append_original_video',
                'type' => Element\Checkbox::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Append original video', // @translate
                ],
                'attributes' => [
                    'id' => 'derivativemedia_append_original_video',
                ],
            ])
            ->add([
                'name' => 'derivativemedia_original_video',
                'type' => CommonElement\OptionalRadio::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Original video after derivation', // @translate
                    'info' => 'The order of the video converters matters. Replace: the derivative of the first converter becomes the original, so put the best quality one first (in the default list, move the mp4 row before the webm row). Delete: the derivatives become the only files and the first one is used for the download link. Applied only when all derivatives are created and checked (size, duration, media type and tracks). The thumbnails and the source name are kept. Irreversible: the derivatives cannot be recreated from the source.', // @translate
                    'value_options' => [
                        'keep' => 'Keep', // @translate
                        'replace' => 'Replace by the derivative of the first converter', // @translate
                        'delete' => 'Delete', // @translate
                    ],
                ],
                'attributes' => [
                    'id' => 'derivativemedia_original_video',
                ],
            ])

            ->add([
                'name' => 'derivativemedia_converters_pdf',
                'type' => OmekaElement\ArrayTextarea::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'Pdf converters', // @translate
                    'info' => 'Each converter is one row with a filepath pattern, a "=", and the gs command (ghostscript, without file).', // @translate
                    'documentation' => 'https://gitlab.com/Daniel-KM/Omeka-S-module-DerivativeMedia#usage',
                    'as_key_value' => true,
                ],
                'attributes' => [
                    'id' => 'derivativemedia_converters_pdf',
                    'rows' => 5,
                ],
            ])
            ->add([
                'name' => 'derivativemedia_ocr_language',
                'type' => Element\Text::class,
                'options' => [
                    'element_group' => 'derivative_media',
                    'label' => 'OCR language for pdf (ocrmypdf)', // @translate
                    'info' => 'Tesseract language codes, e.g. "fra+eng". Used when building a pdf from images or when the pdf has no text layer. Requires ocrmypdf.', // @translate
                ],
                'attributes' => [
                    'id' => 'derivativemedia_ocr_language',
                ],
            ])
        ;
    }
}
