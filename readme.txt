=== ReceiptEdit Invoices for WooCommerce ===
Contributors: receiptedit
Tags: invoice, pdf invoice, e-invoice, xrechnung, credit note
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

PDF invoices, credit notes and EU e-invoices (XRechnung, ZUGFeRD, Factur-X, Peppol) for WooCommerce orders. Free, no monthly limit for shop invoices.

== Description ==

ReceiptEdit Invoices for WooCommerce makes a proper invoice for every order, sends it with the order email and keeps a copy in the order. It uses your free ReceiptEdit account, so your business name, address, tax IDs and logo come from one place.

Connect once with a click. There is no API key to copy.

= What it does =

* Makes PDF invoices automatically when an order reaches the statuses you choose (Processing and Completed by default), or by hand from the order screen.
* Attaches the invoice to the WooCommerce email of your choice (Completed order by default).
* Prints every line with quantity, unit price and SKU, plus shipping, fees, coupons, payment method and paid status.
* Copies taxes exactly: tax per line, several tax rates (for example GST and PST, or state and city tax), and shops that enter prices with tax included. The invoice total always equals the order total, and the order screen tells you if a cent of rounding was needed.
* Makes credit notes for full and partial refunds and attaches them to the refund email.
* Makes packing slips from the order screen.
* EU e-invoices for business customers: XRechnung (UBL or CII), ZUGFeRD and Factur-X (PDF with the XML inside) and Peppol BIS Billing 3.0. Choose the format per customer country. Every e-invoice is checked against the official rules (EN 16931, XRechnung, Peppol, Factur-X) before it is sent, and the result is shown in the order.
* Warns before an invoice is made when something is missing: a business customer in the EU or UK without a VAT number, missing address parts, taxes switched off in a VAT country, or data an e-invoice needs.
* "Check an e-invoice" tool: upload any XRechnung, Peppol, ZUGFeRD or Factur-X file, for example one a supplier sent you, and see if it passes the rules.
* Customers download their invoices and credit notes from My Account. Only the customer who placed the order can open them.
* Bulk action "Create ReceiptEdit invoices" in the orders list, and a ZIP download of all invoices for a date range, with a CSV list for your accountant.
* Invoices in 11 languages (English, Spanish, French, German, Portuguese, Italian, Dutch, Hindi, Arabic, Chinese, Japanese), picked from the customer's language or set by you.
* Your choice of invoice numbers: the shop's order number with a prefix (INV-1234), or ReceiptEdit's own running number.

= Free, no monthly limit for shop invoices =

Invoices, credit notes, packing slips and e-invoices made by this plugin are free and have no monthly limit. ReceiptEdit makes at most 10 documents a minute per shop; larger batches simply wait in the background queue and finish on their own.

Every document carries a small "Made with ReceiptEdit" line at the bottom.

= It never gets in the way of a sale =

Invoices are made in the background with the WooCommerce Action Scheduler. If ReceiptEdit cannot be reached, checkout and emails work as normal, the invoice is tried again later, and the order screen shows what happened.

= Your files stay private =

PDF and XML files are stored in a private folder with a random name inside your uploads folder, blocked from direct access. Customers and shop staff download them through WordPress, which checks who is asking.

== External services ==

This plugin connects to ReceiptEdit (https://receiptedit.com), a service that makes invoice PDFs and e-invoices. ReceiptEdit is run by the makers of this plugin. It is needed to create every document: the plugin does not make documents by itself.

Nothing is sent to ReceiptEdit, and no request of any kind is made to it, until the site owner connects a ReceiptEdit account on the plugin's Account tab. Before that, every screen of the plugin works with data that comes with the plugin (for example the list of invoice layouts).

What is sent and when:

* When you click "Connect your ReceiptEdit account": the shop's host name (as the app name), the address of the plugin's admin page (where ReceiptEdit sends you back) and the shop's home address, to register this shop as an app on your account. Your browser then opens receiptedit.com, where you sign in and approve. After you approve, the plugin exchanges the one-time code for access tokens.
* After connecting, when an invoice, credit note or packing slip is made (automatically at the order statuses you chose, or when you click a button): the order data printed on the document. That is the order number and date, the customer's name, company, billing and shipping address, email, phone and VAT number, the items with prices, SKUs and taxes, shipping, fees, coupons, payment method and paid status. For e-invoices also your shop address, VAT ID, contact details, Peppol ID and bank account (IBAN) as set in the plugin.
* After connecting, before an invoice is made: the same line items and taxes are sent once more to check the totals (nothing is saved for this check).
* After connecting, when a stored file is missing and someone downloads it: the ReceiptEdit document ID, to fetch the file again.
* After connecting, when you click "Check file" on the "Check an e-invoice" tab: the file you chose. It is checked and not stored.
* After connecting, when you open the Account tab: a request for your account email, business details and usage (kept for 10 minutes).
* After connecting, when you open the Settings tab: a request for the list of invoice layouts (kept for a day).
* When the access token expires (after connecting): a request for a new one.
* When you click "Disconnect", or delete the plugin while connected: a request that ends the connection.

Every request also carries the plugin version and the WordPress and WooCommerce versions in the User-Agent header.

ReceiptEdit terms of service: https://receiptedit.com/terms-and-conditions
ReceiptEdit privacy policy: https://receiptedit.com/privacy-policy

The plugin does not load any scripts, styles, fonts or images from other sites, has no analytics or tracking of any kind, and does not track you or your customers.

== Installation ==

1. Install and activate WooCommerce.
2. Install this plugin from Plugins > Add New, or upload the ZIP file, and activate it.
3. Go to WooCommerce > ReceiptEdit and click "Connect your ReceiptEdit account". Sign in or create a free account and click Allow.
4. Check your business details on receiptedit.com (name, address, VAT ID, logo). They are printed on every invoice.
5. Look through the Settings tab. The defaults work for most shops.

== Frequently Asked Questions ==

= Do I need a ReceiptEdit account? =

Yes. It is free. You can create one on the consent screen when you click Connect.

= Is there a limit on how many invoices I can make? =

No monthly limit for documents made by this plugin. There is a short pause if a shop makes more than 10 documents in one minute; the queue handles that for you.

= Can I remove the "Made with ReceiptEdit" line? =

No. Every document has this small line at the bottom. It is what keeps the service free.

= Which e-invoice format should I use? =

Germany: XRechnung for public sector customers and those who ask for it, ZUGFeRD for everyone else (it is a normal PDF with the XML inside). France: Factur-X. Belgium: Peppol BIS. You can set a format per country on the Settings tab. E-invoices are made for business customers only, meaning orders with a company name and a VAT number.

= What does an e-invoice need? =

Your full address, VAT ID and email; for XRechnung also a contact name and phone number. The customer's company, full address and VAT number. Prices must be entered without tax on the e-invoice (the plugin converts them for you). The order screen lists anything missing before the e-invoice is made, and a normal PDF invoice is made in the meantime.

= Where does the customer's VAT number come from? =

From the order fields used by the common EU VAT plugins (for example _billing_vat_number, vat_number, _vat_number, billing_vat). Developers can add more with the receiptedit_invoices_vat_number filter.

= What happens if ReceiptEdit is down? =

Checkout and emails are not affected. The invoice is queued and tried again with growing pauses. The order screen shows the reason and the time of the next try.

= Do the invoice totals always match my orders? =

Yes. The plugin checks the totals with ReceiptEdit before each document is made. WooCommerce can round tax on each line while invoices round tax once per rate, which can differ by a cent; in that case a visible "Rounding difference" line keeps the total equal to the order. Turning on "Round tax at subtotal level" in WooCommerce > Settings > Tax avoids it.

= Are invoices kept when I deactivate or delete the plugin? =

Deactivating keeps everything. Deleting the plugin removes its settings and the connection, but keeps the PDF files and the invoice data on your orders unless you turned on "Also delete the stored invoice files" on the Settings tab.

= Does it work with High-Performance Order Storage (HPOS)? =

Yes, and with the block checkout.

== Screenshots ==

1. Connect your ReceiptEdit account with one click and see the business details printed on your invoices.
2. The ReceiptEdit box on the order screen: download the invoice and e-invoice, see the e-invoice check result, regenerate, packing slip.
3. The orders list with the invoice number and e-invoice format of each order, and the bulk action.
4. Settings: when to make invoices, numbering, language, emails, credit notes and e-invoice formats per country.
5. Check an e-invoice: upload an XRechnung, Peppol, ZUGFeRD or Factur-X file and see what fails.
6. An invoice made from a WooCommerce order.

== Changelog ==

= 1.0.1 =
* No request of any kind is made to ReceiptEdit before an account is connected. The Settings tab uses the bundled list of layouts until then, and the e-invoice checker asks you to connect first.
* E-invoice uploads are handled with wp_handle_upload(): XML or PDF only, stored briefly in the private folder and deleted right after reading.
* All request values are sanitized as they are received.
* The "connect your account" hint shows on the Plugins screen only and can be dismissed for good.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.1 =
Nothing is sent to ReceiptEdit before you connect, safer e-invoice uploads.

= 1.0.0 =
First release.
