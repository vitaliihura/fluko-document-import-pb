<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Document\LossKind;
use Fluko\DocImport\Domain\Docx\DocumentIssue;
use Fluko\DocImport\Infrastructure\Import\ImportIssue;

defined('ABSPATH') || exit;

/** Sentences for everything the import can report. */
final class Labels
{
    public static function document(DocumentIssue $issue): string
    {
        return match ($issue) {
            DocumentIssue::Unreadable => __('The file could not be opened. Upload it again.', 'fluko-document-import'),
            DocumentIssue::NotDocx => __('This kind of file cannot be imported. Choose a Word document (.docx), a PDF, a Markdown file (.md) or a .zip archive with Markdown files and pictures.', 'fluko-document-import'),
            DocumentIssue::NotUtf8 => __('The text is in an old encoding. Open the file in a text editor, save it as UTF-8 and upload it again.', 'fluko-document-import'),
            DocumentIssue::OldFormat => __('This is the old .doc format. Open the file in Word, choose File > Save As and pick Word Document (.docx).', 'fluko-document-import'),
            DocumentIssue::Encrypted => __('The document is protected with a password. In Word remove it in File > Info > Protect Document, save the file and upload it again.', 'fluko-document-import'),
            DocumentIssue::TooLarge => __('The document is too large to read. Split it into several files and import them one by one.', 'fluko-document-import'),
            DocumentIssue::Broken => __('The document is damaged. Open it in Word, save a new copy and upload the copy.', 'fluko-document-import'),
            DocumentIssue::Forbidden => __('The document contains code that Word never writes, so it was not opened. Save a new copy in Word and upload the copy.', 'fluko-document-import'),
            DocumentIssue::Stuck => __('The server stops at the same place of the file every time. What has been read is kept. Ask the hosting provider to raise memory_limit of PHP, then continue.', 'fluko-document-import'),
            DocumentIssue::NoText => __('No text was found in the document. Check that this is the right file.', 'fluko-document-import'),
        };
    }

    public static function import(ImportIssue $issue): string
    {
        return match ($issue) {
            ImportIssue::NotFound => __('This import does not exist any more. Go back to the list of documents.', 'fluko-document-import'),
            ImportIssue::AlreadyStarted => __('This import has already started. Go back to the list of documents.', 'fluko-document-import'),
            ImportIssue::PageFailed => __('A page could not be saved. Try again or undo the import. The reason is in the plugin log on the Diagnostics tab.', 'fluko-document-import'),
            ImportIssue::NotLast => __('Only the last import of a document can be undone.', 'fluko-document-import'),
            ImportIssue::NoBuilder => __('These pages are made in a page builder that is turned off now. Turn its plugin on and try again.', 'fluko-document-import'),
            ImportIssue::Unfinished => __('The last import of this document is not finished. Open the document, finish or undo it, then upload the new version.', 'fluko-document-import'),
            ImportIssue::CannotUndo => __('This import cannot be undone.', 'fluko-document-import'),
            ImportIssue::BadLink => __('This link does not lead to a document. Copy the address of a Google document from the browser, or a direct https link to a .docx, .md or .zip file.', 'fluko-document-import'),
            ImportIssue::LinkClosed => __('The document is not open for everyone who has the link. In Google Docs press Share and choose Anyone with the link under General access.', 'fluko-document-import'),
            ImportIssue::LinkMissing => __('There is no document at this address any more. Check the link.', 'fluko-document-import'),
            ImportIssue::LinkFailed => __('The document could not be downloaded. Try again in a few minutes, and if it repeats, download the file yourself and upload it.', 'fluko-document-import'),
            ImportIssue::NoUser => __('The user who turned the checks on is not an administrator any more. Save the settings of the checks again.', 'fluko-document-import'),
        };
    }

    /** Why the last check of a link failed. */
    public static function check(string $issue): string
    {
        $import = ImportIssue::tryFrom($issue);
        $document = DocumentIssue::tryFrom($issue);

        return match (true) {
            $import !== null => self::import($import),
            $document !== null => self::document($document),
            default => __('Something went wrong. The reason is in the plugin log on the Diagnostics tab.', 'fluko-document-import'),
        };
    }

    public static function loss(LossKind $kind): string
    {
        return match ($kind) {
            LossKind::Formula => __('Formulas', 'fluko-document-import'),
            LossKind::Chart => __('Charts', 'fluko-document-import'),
            LossKind::Diagram => __('SmartArt diagrams', 'fluko-document-import'),
            LossKind::Shape => __('Drawn shapes', 'fluko-document-import'),
            LossKind::EmbeddedObject => __('Embedded objects', 'fluko-document-import'),
            LossKind::ImageFormat => __('Pictures in a format browsers do not show', 'fluko-document-import'),
            LossKind::ExternalImage => __('Pictures stored outside the file', 'fluko-document-import'),
            LossKind::CroppedImage => __('Cropped pictures', 'fluko-document-import'),
            LossKind::NestedTable => __('Tables inside tables', 'fluko-document-import'),
            LossKind::Symbol => __('Symbols of special fonts', 'fluko-document-import'),
            LossKind::Index => __('Index or list of figures', 'fluko-document-import'),
            LossKind::Comment => __('Comments', 'fluko-document-import'),
            LossKind::DeletedText => __('Text deleted in tracked changes', 'fluko-document-import'),
            LossKind::HiddenText => __('Hidden text', 'fluko-document-import'),
            LossKind::DeadLink => __('Links to a place that does not exist', 'fluko-document-import'),
            LossKind::LocalLink => __('Links to files on a computer', 'fluko-document-import'),
        };
    }

    /** What happens to it on the page. */
    public static function lossResult(LossKind $kind): string
    {
        return match ($kind) {
            LossKind::Formula, LossKind::Chart, LossKind::Diagram, LossKind::EmbeddedObject, LossKind::ImageFormat, LossKind::ExternalImage => __('The place is marked in the text, add a picture there by hand.', 'fluko-document-import'),
            LossKind::Shape => __('Left out, the text inside is kept.', 'fluko-document-import'),
            LossKind::CroppedImage => __('Imported whole, without cropping.', 'fluko-document-import'),
            LossKind::NestedTable => __('Imported as text inside the cell.', 'fluko-document-import'),
            LossKind::Symbol => __('Left out, the font has no matching character.', 'fluko-document-import'),
            LossKind::Index => __('Left out, page numbers mean nothing on a site.', 'fluko-document-import'),
            LossKind::Comment, LossKind::DeletedText, LossKind::HiddenText => __('Left out on purpose, so that nothing private is published.', 'fluko-document-import'),
            LossKind::DeadLink, LossKind::LocalLink => __('Imported as plain text without a link.', 'fluko-document-import'),
        };
    }

    public static function pages(int $count): string
    {
        /* translators: %s: number of pages. */
        return sprintf(_n('%s page', '%s pages', $count, 'fluko-document-import'), number_format_i18n($count));
    }

    /** The server stopped the request, so there is no other answer to show. */
    public static function serverStopped(): string
    {
        return __('The server stopped before the file was read, most likely because of too little memory. Ask the hosting provider to raise the PHP memory limit to 256 MB, or split the document into two files.', 'fluko-document-import');
    }
}
