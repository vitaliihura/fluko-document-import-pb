=== Fluko Document Import ===
Contributors: vitaliihura
Tags: import, docx, pdf, google docs, markdown
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn a large Word, PDF, Markdown or Google document into linked pages and update the same pages from the next version.

== Description ==

A manual, a handbook or a policy often lives in a document, and the site needs it as pages. Copying it by hand takes days, breaks the links between chapters, and every new version of the file starts the work again.

Upload the file or paste a link. The plugin splits the document at the headings into a tree of WordPress pages, turns the cross references into links between those pages and puts the pictures into the media library. When the document changes, the same pages are updated, their addresses stay, and the edits you made on the site are not lost.

The plugin is free, there is no paid version. Documents are read on your own server and in your browser, their text is not sent to other services.

= What can be imported =

* Word documents (.docx), also those saved by Google Docs and LibreOffice.
* A Google document by its link, if anyone with the link can view it. A direct link to a .docx, .md or .zip file works too.
* PDF files. Headings, lists, tables, links and notes are taken from the structure of the file. If there is none, the plugin works them out from the outline, the size of the letters and the places of the text. The original document gives a better result, so upload it if you have it.
* Markdown: one .md file or a .zip archive with several files and pictures.

= See the pages before they exist =

* The preview shows the whole tree of pages. Choose at which heading level a new page starts, where the document goes and which status the pages get, rename a page or leave it out.
* A list shows what a page cannot hold, for example equations or charts, with the section for each place.
* If Elementor is active, choose whether the pages are edited in the WordPress editor or in Elementor.
* Pages can be created as drafts, pending review, private or published. Whatever you choose, visitors see nothing until the whole document is ready. Drafts are published later with one button.

= What is kept =

* Headings, bold and italic text, quotes, subscript and superscript.
* Links between chapters, to numbered sections, tables and bookmarks, and links to other sites.
* Lists with several levels and with numbering that goes on after a paragraph. Numbers like 4.2. or b) stay exactly as they are in the document, because other places refer to them.
* Tables with merged cells and captions.
* Footnotes and endnotes, as WordPress footnotes on each page.
* Pictures with their captions and alternative texts.
* Everything becomes normal WordPress blocks or, if you choose so, Elementor widgets, so the pages can be edited as usual.

= Update from a new version of the file =

* Pages are recognised by their text, also when a chapter was renamed, moved or got another number. Addresses stay the same.
* The next screen shows every change before it happens: new pages, updated pages, pages without changes and chapters that are no longer in the file.
* A page that was edited only on the site keeps the edits. If both the page and the file changed, you compare the two texts side by side and choose.
* Pages of chapters that left the file are listed, never deleted.

= Updates on a schedule =

A document imported by a link can be checked every hour, day or week. You choose what happens when it has changed: the pages are updated at once, or you get a letter and look at the changes first. If the link stops working, you get one letter about it.

= Undo =

The last import or update can be undone. You see first how many pages go to the trash and how many get their old text back. Pages you changed after the import stay, unless you say otherwise.

= Made for large files =

Files are uploaded in pieces, so the upload limit of the hosting does not matter, and the work is done in short steps. After a break in the connection, a closed browser tab or a stopped server it goes on from the same place. A document with a table of 60 000 rows was imported in about a minute on a server with half a processor core, 128 MB of memory and an upload limit of 1 MB, although the server was stopped three times on the way.

= What is not imported =

Headers and footers, colours, fonts and page layout stay in the document, the pages look the way your theme shows them. Equations, charts, drawings and pictures in EMF or WMF format leave a visible mark in the text, so you can add a picture there. Comments, hidden text and text deleted in tracked changes are left out on purpose. A scanned PDF has no text to import, recognize it in a PDF program first.

= Logs and diagnostics =

The plugin keeps its own log of errors and warnings and reports problems in Tools > Site Health. Fluko Doc Import > Diagnostics shows recent errors, the log and a debug mode that switches itself off. No personal data is written to the log.

= External services =

The plugin connects to other servers only when you paste a link to a document.

* A link to a Google document: your server downloads the document from Google Docs (docs.google.com and googleusercontent.com). This happens when you import the link, when you press Check now and on the schedule you turned on. Google gets the address of the document and the IP address of your server. The service is provided by Google: [terms of service](https://policies.google.com/terms), [privacy policy](https://policies.google.com/privacy).
* Any other link: your server downloads the file from the address you entered, at the same moments. That site gets the IP address of your server.

Without a link nothing is requested from other servers.

= Source code =

The full source, including the uncompressed JavaScript and SCSS in `assets/src`, is in this plugin and on GitHub: https://github.com/vitaliihura/fluko-document-import-pb. To build the assets run `npm ci && npm run build`.

PDF files are read with PDF.js 6.5.438 by Mozilla, licensed under Apache License 2.0. It is bundled in `assets/dist/pdfjs` as Mozilla releases it, only the file extension is .js instead of .mjs, and it is loaded only when a PDF is chosen. Its source: https://github.com/mozilla/pdf.js/tree/v6.5.438.

= Fonts =

The settings screens use the Inter and Unbounded fonts, bundled with the plugin and loaded only on its own admin screens. Both are licensed under the SIL Open Font License 1.1: https://openfontlicense.org.

== Installation ==

1. Install the plugin on the Plugins screen and activate it.
2. Open Fluko Doc Import and choose a file or paste a link.
3. Check the pages in the preview and press Create pages.
4. If you kept them as drafts, look at the pages and publish them.

== Frequently Asked Questions ==

= What are the requirements? =

WordPress 6.7 or newer and PHP 8.1 or newer with the zip, dom and xmlreader extensions. Almost every hosting has them.

= My document has no headings, only bold lines. Will it work? =

Yes. If short bold lines are found, the preview offers to treat them as headings. Real heading styles in Word give a better result: put the cursor in a title and choose Heading 1 or Heading 2 on the Home tab.

= My PDF was imported with mistakes. What can I do? =

A PDF keeps places of letters, not paragraphs, so some files cannot be read exactly. Look at the preview first. If the document exists in Word or Google Docs, import that. If only the PDF exists, open it in Word and save it as .docx: Word may read it better.

= The Google document is not found. Why? =

The site opens the link as an unknown visitor. In Google Docs press Share and choose Anyone with the link, the Viewer role is enough.

= How exact is the schedule? =

It works through the tasks of WordPress, which start when somebody visits the site. On a site with few visitors the check comes later.

= Can I import old .doc files? =

No. Open the file in Word, choose File > Save As and pick Word Document (.docx).

= Will an update overwrite my edits? =

Only if you choose that. A page edited on the site keeps its text. If the same chapter changed in the file too, you decide for that page.

= Do the addresses of pages change after an update? =

No. A page keeps the last part of its address, even if the chapter gets another title. If a chapter moves under another one, WordPress shows the page at the new place and redirects visitors from the old address.

= Can I import into posts or products? =

Pages are created in a content type that can have pages under pages, such as Pages or a documentation type of your theme. Posts and products cannot hold a tree.

= Does it work with page builders and multilingual plugins? =

Imported pages are normal WordPress pages with blocks, any theme can show them.

With Elementor the pages can be made of its widgets: choose it on the preview. A page you changed in Elementor is treated as edited on the site and keeps the edits after an update. If you choose the file version for a page that was imported as blocks and rebuilt in Elementor later, it goes back to the WordPress editor. Developers can add other builders with the `fluko_docimport_page_builders` filter.

With Polylang the pages get the default language, and an update never changes your translations of them. TranslatePress translates them like any other page. WPML was not tested.

= Who can import? =

Administrators only.

= What happens to the uploaded file? =

It is deleted right after the import. A file that was uploaded but not imported is deleted after three days.

= What happens when I delete the plugin? =

The pages and pictures always stay. The records about documents stay too, so that a later installation can go on with updates, unless you turn on their deletion on the Settings tab.

== Screenshots ==

1. The preview: how the document turns into pages, before anything is created
2. A new version of the file: every change is shown before it happens
3. The text on the site and in the new file side by side
4. An imported document with its pages
5. An imported page on the site
6. A document is chosen as a file or by a link to Google Docs

== Changelog ==

= 1.0.0 =
* First release.
