# Fluko Document Import

![Fluko Document Import](.wordpress-org/banner-1544x500.png)

Turns a large Word, PDF, Markdown or Google document into a tree of linked
WordPress pages and updates the same pages from the next version.

The plugin is free, there is no paid version. Documents are read on your own
server and in your browser. The plugin connects to another server only when you
paste a link to a document.

## What it does

<img src=".wordpress-org/screenshot-6.png" alt="The first screen: choose a file or paste a link" width="820">

- Reads .docx files, PDF, Markdown (one file or a .zip with pictures) and a
  Google document by its link.
- Splits the document at its headings into pages under pages. The preview shows
  the tree before anything is created.
- Keeps links between chapters, lists with their numbering, tables with merged
  cells, footnotes, captions and pictures. The result is normal WordPress
  blocks or, if you choose so, Elementor widgets.
- Updates the same pages from a new version of the document. Addresses stay, a
  renamed or moved chapter is recognised by its text.
- Keeps the edits made on the site. If a page changed in both places, the two
  texts are shown side by side.
- Checks a linked document every hour, day or week, and updates the pages or
  sends you a letter first.
- Undoes the last import or update.
- Works in short steps and goes on from the same place after a break, so large
  documents import on a small hosting too.
- Translations to Ukrainian and Russian.

| The pages before they exist | What an update changes |
|---|---|
| ![The preview of the pages a document turns into](.wordpress-org/screenshot-1.png) | ![Every change is shown before it happens](.wordpress-org/screenshot-2.png) |

| Two versions side by side | An imported document |
|---|---|
| ![The text on the site and in the new file](.wordpress-org/screenshot-3.png) | ![The document with its pages](.wordpress-org/screenshot-4.png) |

A page on the site:

<img src=".wordpress-org/screenshot-5.png" alt="An imported page with a table" width="560">

## Limits

- Equations, charts, drawings and EMF or WMF pictures leave a visible mark in
  the text instead of the object.
- A scanned PDF has no text to import, recognize it in a PDF program first.
- A PDF keeps places of letters, not paragraphs. If the original document
  exists, it gives a better result.
- Old .doc files have to be saved as .docx first.

## Requirements

- WordPress 6.7 or newer
- PHP 8.1 or newer with the zip, dom and xmlreader extensions

## Installation

Download the archive from the release on this page and upload it on the
Plugins screen. Then open Fluko Doc Import in the admin menu and choose a file
or paste a link. A Google document has to be open to anyone with the link.

## Help

Questions and bug reports go to support@vitaliihura.com. Security issues go to
the same address with Security in the subject, see [SECURITY.md](SECURITY.md).

## For developers

The compiled scripts and styles in `assets/dist` are built from `assets/src`:

```bash
npm ci && npm run build
```

Every hook appeared in 1.0.0, signatures stay stable within a minor version.

| Hook | Type | What it is for |
|---|---|---|
| `fluko_docimport_loaded` | action | Runs after the plugin has built its modules: `$plugin` |
| `fluko_docimport_page_saved` | action | The import is done with a page: `$page_id, $document_id, $change` |
| `fluko_docimport_import_finished` | action | After the last page of an import or an update: `$document_id, $page_ids` |
| `fluko_docimport_import_undone` | action | After an import or an update is undone: `$document_id` |
| `fluko_docimport_post_types` | filter | Content types a document can be imported to: `$types` |
| `fluko_docimport_page_slug` | filter | Address of a new page: `$slug, $title` |
| `fluko_docimport_page_builders` | filter | Page builders that can hold imported pages: `$builders` |
| `fluko_docimport_page_content` | filter | Blocks of a page before they are saved: `$content, $page_id, $document_id` |
| `fluko_docimport_log_directory` | filter | Folder of the plugin log: `$directory` |
| `fluko_docimport_log_retention_days` | filter | How many days the log is kept: `$days` |

## License

GPL-2.0-or-later. PDF files are read with PDF.js by Mozilla, Apache License
2.0, bundled in `assets/dist/pdfjs`.
