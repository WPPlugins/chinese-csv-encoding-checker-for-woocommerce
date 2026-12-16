=== Chinese CSV Encoding Checker for WooCommerce ===
Contributors: lawrencelam
Tags: woocommerce, csv encoding, big5, chinese csv, product import
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fix garbled Big5/GBK Chinese supplier CSVs before WooCommerce import, with repaired UTF-8 download and SKU/variation checks.

== Description ==

Chinese supplier spreadsheet importing as garbled text? If your product CSV came from a 1688, Taobao, Alibaba or local wholesaler export, it is probably encoded in Big5 or GBK instead of UTF-8 — and WooCommerce will happily import the mojibake into your live store. This plugin detects the encoding, shows you the decoded product names, and gives you a **repaired UTF-8 file to download**, before anything touches your catalogue.

Upload the CSV in wp-admin and get a plain-language report:

* **Big5 / GBK / Shift-JIS encoding detection and repair** — identifies legacy Chinese and Japanese encodings, previews the first product names as decoded so you can confirm they read correctly, and offers a one-click repaired UTF-8 (BOM) download of the same file. Encoding fix only: your columns and data are otherwise untouched.
* **Duplicate and missing SKUs** — the usual cause of imports overwriting products or creating duplicates on re-import.
* **Orphan variations** — variation rows whose parent SKU does not appear in the file, and variations with no parent at all.
* **Price mistakes** — non-numeric or negative prices, sale price higher than regular price, currency symbols WooCommerce does not expect.
* **Stock mistakes** — non-whole-number or negative stock quantities.
* **Missing columns and empty names** — required Name/SKU columns, recommended Type/Regular price columns, blank product names.
* **Downloadable error report (CSV)** — every issue with its CSV line number, ready to hand to whoever supplied the file.

What this plugin does **not** do:

* It does not import anything and never changes your products. It is a checker, not an importer.
* It does not send your file anywhere. The check runs on your own server. The uploaded file itself is read once and not kept; to make the downloads work, the report and — for files up to 2 MB — a repaired UTF-8 copy are stored temporarily on your own server (a WordPress transient) for up to 15 minutes, then deleted on download or expiry.
* It does not track you, phone home, or require an account or API key.

Access is limited to users who can manage WooCommerce, the same people who could run an import.

This plugin is not affiliated with or endorsed by WooCommerce or Automattic. WooCommerce is a trademark of Automattic Inc.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the WordPress.org plugin directory.
2. Activate the plugin.
3. Go to **WooCommerce → Chinese CSV Checker**.
4. Choose your product CSV and click **Check this file**.

== Frequently Asked Questions ==

= Does this plugin import my products? =

No. It only reads the file and reports problems. Use WooCommerce's built-in importer (or your usual tool) once the report is clean.

= My supplier file imports as garbled Chinese. Can this help? =

Yes — that is exactly what it is built for. If the file is encoded in Big5 or GBK instead of UTF-8, the report says so, shows how the first product names decode, and lets you download a repaired UTF-8 version of the same file to import instead.

= Is my catalogue data sent to a third party? =

No. There are no external requests, no tracking and no account. The uploaded file is processed on your server and the original is not kept. So that you can download them, the report and — for files up to 2 MB — the repaired UTF-8 copy are stored temporarily on your own server (a WordPress transient) for up to 15 minutes, then deleted on download or expiry.

= What file size and row limits are there? =

Files up to 10 MB, checking up to 50,000 product rows. Larger files are reported as truncated rather than silently half-checked.

= Does it check whether SKUs already exist in my store? =

Not in this version. It checks the file itself: duplicates within the file, missing values, and variation parents that are absent from the file. Comparing against your live catalogue is planned if there is demand — tell us in the support forum if you need it.

= Why does a variation with a numeric parent get a warning? =

Numeric parents are product IDs from the store the file was exported from. They only match on that same store. A parent SKU is safer when importing into a new store.


== Changelog ==

= 0.1.1 =
* Declare the WooCommerce dependency with the Requires Plugins header, remove the unneeded translation-loading call, and disclose the temporary 15-minute on-server storage of the report and repaired file used for downloads.

= 0.1.0 =
* First release: Big5/GBK/GB2312/Shift-JIS/UTF-16 encoding detection with decoded preview and repaired UTF-8 download, duplicate/missing SKU checks, orphan variation checks, price and stock validation, missing-column and empty-name checks, downloadable CSV error report.
