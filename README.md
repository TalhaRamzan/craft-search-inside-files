# Search Inside Files

Makes the text inside your PDF and Word files searchable with Craft's own search.

Upload `travel-policy.pdf`, search for "mileage", and Craft finds it. It works in the control panel and in your templates, with no search server and no outside service.

## What it does

- Reads PDF and Word (`.docx`) files when they are uploaded, replaced or indexed
- Adds the text to Craft's search index, so `craft.assets().search()` just works
- Reads the files you already have when you install it
- Shows excerpts with the matching words marked
- Lists the files that have no searchable text, and why
- Leaves private volumes alone, unless you include them
- Works on MySQL and Postgres, also for long files

Files are read on your own server, in Craft's queue. Nothing is sent anywhere.

## Requirements

- Craft CMS 5.3 or later
- PHP 8.2 or later

## Installation

```bash
composer require talharamzan/craft-search-inside-files
```

```bash
php craft plugin/install search-inside-files
```

Existing files are queued right away. Large libraries take a while, depending on your queue.

## Searching

In the control panel, use the search box on the Assets page.

In a template:

```twig
{% set query = craft.app.request.getQueryParam('q') %}

{% if query %}
  {% for file in craft.assets().volume('documents').search(query).orderBy('score').all() %}
    <h3><a href="{{ file.url }}">{{ file.title }}</a></h3>
    <p>{{ craft.searchInsideFiles.excerpt(file, query) }}</p>
  {% endfor %}
{% endif %}
```

| Method | Returns |
|---|---|
| `craft.searchInsideFiles.excerpt(asset, query, length)` | The part that matches, with `<mark>` around the words. The rest is escaped. `length` is 200 characters unless you set it. |
| `craft.searchInsideFiles.text(asset)` | All the text of the file |

To search only the text of files, use `filetext:mileage`.

## Private files

Searching finds a file by the words inside it, and Craft's search doesn't check who is searching. So only volumes with public URLs are read, unless you choose others in **Settings → Plugins → Search Inside Files**.

If you include a private volume, limit the queries on your public pages to public volumes, as in the example above. Otherwise visitors can learn which words your private files contain.

If a volume becomes private later, its text is taken out of the search index the next time Craft's queue runs.

## Commands

```bash
php craft search-inside-files/files/status
```

```bash
php craft search-inside-files/files/index
```

Add `--force` to read every file again. The same buttons are under **Utilities → Search Inside Files**.

## Limits

- **Scans** have no text, so they can't be found. They are listed in the utility.
- **Password-protected files** and old `.doc` files are not read.
- **Files over 20 MB** are skipped. You can change this in the settings.
- **Exact phrases and `*word` searches** only see the start of long files: about the first 2 KB of text on Postgres, and part or none of files with more than about 62 KB of text on MySQL. Ordinary words are found anywhere in the file.
- **Extremely long files on MySQL:** if the different words in one file add up to more than 60 KB, a search for several words may miss it, and beyond about 180 KB the last words are left out.
- **Right after a large import on MySQL 8.0**, a search can briefly miss a file until MySQL refreshes its table statistics. `ANALYZE TABLE searchindex` (with your table prefix) does that at once.
- **Arabic, Hebrew and other right-to-left PDFs** need `pdftotext`, see below.

## Better PDF reading with pdftotext (optional)

PDFs are read with PHP by default, which works on any host. If your server has `pdftotext` (part of Poppler), it is faster, uses less memory and reads right-to-left text correctly. Set its path in `.env`:

```
SEARCH_INSIDE_FILES_PDFTOTEXT=/usr/bin/pdftotext
```

## Support

Please open an [issue](https://github.com/TalhaRamzan/craft-search-inside-files/issues). If a file can't be read, attach it if it isn't confidential.
