<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

defined('ABSPATH') || exit;

/** The same form for a new document and for a new version of one. */
final class UploadForm
{
    /**
     * @param string $url Of the plugin, ends with a slash.
     * @param int $documentId 0 for a new document.
     */
    public static function render(string $url, int $documentId = 0): void
    {
        ?>
            <form class="fluko-docimport__upload" data-docimport-upload data-document="<?php echo esc_attr((string) $documentId); ?>"
                data-chunk="<?php echo esc_attr((string) self::chunk()); ?>" data-empty="<?php esc_attr_e('Choose a file or paste a link.', 'fluko-document-import'); ?>" data-uploading="<?php esc_attr_e('Uploading...', 'fluko-document-import'); ?>"
                data-pdf="<?php echo esc_attr((string) wp_json_encode(self::pdf($url))); ?>">
                <div class="fluko-admin__field">
                    <label class="fluko-label" for="fluko-docimport-file"><?php esc_html_e('File of the document', 'fluko-document-import'); ?></label>
                    <input class="fluko-field fluko-field--file" type="file" id="fluko-docimport-file" name="file"
                        accept=".docx,.pdf,.md,.markdown,.zip" aria-describedby="fluko-docimport-file-hint">
                    <p class="fluko-admin__field-hint" id="fluko-docimport-file-hint">
                        <?php esc_html_e('Word (.docx), PDF, Markdown (.md) or a .zip with Markdown files and pictures.', 'fluko-document-import'); ?>
                    </p>
                </div>
                <div class="fluko-admin__field">
                    <label class="fluko-label" for="fluko-docimport-link"><?php esc_html_e('Or a link', 'fluko-document-import'); ?></label>
                    <input class="fluko-field" type="url" id="fluko-docimport-link" name="link" placeholder="https://docs.google.com/document/d/..." aria-describedby="fluko-docimport-link-hint">
                    <p class="fluko-admin__field-hint" id="fluko-docimport-link-hint">
                        <?php esc_html_e('A Google document open to anyone with the link, or a direct link to a file.', 'fluko-document-import'); ?>
                    </p>
                </div>
                <button type="submit" class="fluko-btn <?php echo $documentId > 0 ? 'fluko-btn--ink' : 'fluko-btn--accent'; ?>" disabled data-busy="<?php esc_attr_e('Reading the file...', 'fluko-document-import'); ?>"><?php $documentId > 0 ? esc_html_e('Upload and compare', 'fluko-document-import') : esc_html_e('Upload and preview', 'fluko-document-import'); ?></button>
            </form>
            <div class="fluko-admin__message fluko-admin__message--error" role="alert" data-docimport-error hidden><p></p></div>
            <div class="fluko-admin__message fluko-admin__message--success" role="status" data-docimport-success hidden><p></p></div>
        <?php
    }

    /**
     * A PDF is read in the browser: the server gets the text and pictures.
     *
     * @return array{base: string, reading: string, messages: array<string, string>}
     */
    private static function pdf(string $url): array
    {
        return [
            'base' => $url . 'assets/dist/pdfjs/',
            'reading' => __('Reading the PDF...', 'fluko-document-import'),
            'messages' => [
                'scan' => __('This PDF has only pictures of pages, without a text. Recognize the text in a PDF program (OCR) and upload the result.', 'fluko-document-import'),
                'password' => __('This PDF is protected with a password. Save a copy without it and upload the copy.', 'fluko-document-import'),
                'broken' => __('This PDF is damaged. Open it, save a new copy and upload the copy.', 'fluko-document-import'),
                'old' => __('PDF files could not be read in this browser. Update it or use another one.', 'fluko-document-import'),
                'failed' => __('This PDF could not be read. If you have the original document, upload it instead.', 'fluko-document-import'),
            ],
        ];
    }

    /**
     * Files go in pieces, so the limit of the server on uploads does not
     * matter. The rest of the request needs a little room too.
     */
    private static function chunk(): int
    {
        return (int) max(64 * KB_IN_BYTES, min(2 * MB_IN_BYTES, wp_max_upload_size()) - 16 * KB_IN_BYTES);
    }
}
