=== Mzyan for WooCommerce ===
Contributors: mzyanapp
Tags: invoice, woocommerce, morocco, vat, credit note
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn WooCommerce orders into Mzyan invoices (factures) and refunds into credit notes, with VAT (TVA) and the client's ICE. For businesses in Morocco.

== Description ==

[Mzyan](https://mzyan.com/) is an online invoicing service for businesses in Morocco: quotes, invoices (factures), credit notes (avoirs), payments (règlements), stock and VAT (TVA). This plugin connects your WooCommerce shop to your Mzyan account, so that your online orders are invoiced there without being typed again.

= What it does =

* Invoices each order when it reaches the statuses you choose (Completed by default), in the background: your checkout is not slowed down. You can also invoice an order with the "Create the invoice" button of its Mzyan box, or several orders with the "Create Mzyan invoices" bulk action.
* Issues the invoice (Mzyan gives it its final number) and records the payment of paid orders, with the Mzyan payment method you choose for each payment gateway: cash, card, bank transfer or direct debit (cheques and bills of exchange are left for you to record in Mzyan). An order that is not paid yet (cash on delivery, bank transfer) gets a draft invoice, issued once the order is paid or completed. Or leaves every invoice as a draft, for you to check and issue in Mzyan: once you issue or delete it there, the plugin takes it into account within the hour.
* Writes the lines with the amounts WooCommerce calculated: prices excluding VAT, the VAT rate of each line, coupons as discounts, shipping and fees. Before the invoice is created, its total is compared with the order total: beyond a rounding difference of a centime per line, no invoice is created.
* Customers: each individual gets a Mzyan client record (or, if you prefer, all individuals share one). A business that gives its ICE at checkout is invoiced under its company name and ICE. An order goes to an existing client record only when it matches it.
* Adds an optional ICE field (15 digits) for business customers, in the Checkout block and in the classic checkout. You can correct it on the order screen.
* Links each line to the Mzyan article whose reference (or, failing that, barcode) is the product SKU, so that Mzyan's stock follows your sales. It can also create the missing articles.
* Turns each refund of an invoiced order into a credit note. A cancelled order has its draft invoice deleted, or its issued invoice credited.
* Optional: updates the stock of your products from Mzyan every 15 minutes.
* Shows the invoice and its credit notes on the order screen, with their PDF once issued and a link to open the invoice in Mzyan, and adds a "Mzyan" column to the orders list.
* Lets your customers download their invoices and credit notes (PDF) from My account.
* Works with High-Performance Order Storage (HPOS) and the classic order storage, and with the Cart and Checkout blocks and the classic checkout.

= Built to be safe =

* An issued invoice is never changed: corrections go through credit notes.
* Nothing is created twice. Each step is saved on the order and each request that writes to Mzyan carries an idempotency key, so a timeout or an outage is simply retried later, automatically.
* Nothing is made up. When an order cannot be invoiced as it is (another currency than your Mzyan books, a negative fee, a VAT rate Mzyan does not accept), no invoice is created and the order says why.
* When Mzyan asks for a confirmation before issuing an invoice, the invoice stays a draft until someone clicks "Confirm and issue" on the order.
* A copy of your site (staging) does not invoice in your real Mzyan business: when the site address or its environment type changes, invoicing pauses until you resume it.
* Your API key is stored encrypted, or can be defined in wp-config.php. API keys are never logged; e-mail addresses and long numbers (ICE, phone) are masked.

= What you need =

* WooCommerce 11.2 or later.
* A Mzyan account. The API is included in every plan and in the free trial. Plans and prices are on [mzyan.com](https://mzyan.com/tarifs/).
* An API key, created in Mzyan under Settings > Integrations (Réglages > Intégrations).
* Orders in the currency of your Mzyan books.

The plugin copies your orders into Mzyan as they are. The content of your invoices, and your accounting and tax obligations, remain your responsibility.

WooCommerce is a registered trademark of Automattic Inc.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. In Mzyan, open Settings > Integrations and create an API key with these rights: clients (read, write), products (read), documents (read, write, issue) and payments (write). Add documents (send) to e-mail invoices, products (write) to create missing articles, and stock (read) to update stock levels. The Mzyan user who creates the key needs a role that can view, prepare and issue invoices, and view, create and edit clients.
3. In WordPress, go to WooCommerce > Settings > Integration > Mzyan, paste the key and save. The screen shows the Mzyan business it is connected to.
4. Choose when orders are invoiced, how each payment method is recorded and the other options, then save.

For more safety, define the key in wp-config.php instead, so that it is never stored in the database, and in Mzyan, limit the key to the IP addresses of your server:

`define( 'MZYAN_WC_API_KEY', 'mz_live_...' );`

A key saved earlier in the settings is then deleted from the database the next time you open them. On a multisite network, MZYAN_WC_API_KEY applies to every site: use it only if all sites invoice in the same Mzyan business; otherwise save a key on each site.

Invoices are created by WooCommerce's background jobs (Action Scheduler). If your host disables WP-Cron (DISABLE_WP_CRON), set up a real cron job on your server.

== Frequently Asked Questions ==

= Is the plugin free? Do I need a Mzyan account? =

The plugin is free. Mzyan is a paid service with a free trial, and the plugin needs a Mzyan account. The API it uses is included in every plan and in the trial. See the plans on [mzyan.com](https://mzyan.com/tarifs/).

= What data is sent to Mzyan, and when? =

The "External services" section below lists everything the plugin sends, and when.

= When is an order invoiced? =

When it reaches one of the statuses you choose (Completed by default). If it is not paid yet (cash on delivery while it is Processing, a bank transfer On hold), its invoice is created as a draft, then issued automatically once the order is paid or completed. You can also invoice an order in another status (except pending payment, failed, cancelled or refunded) with the "Create the invoice" button of the Mzyan box on the order screen, which does not wait for the payment, or several orders with the "Create Mzyan invoices" bulk action of the orders list.

= What happens to the orders placed before I connected the plugin? =

Orders created more than 7 days before the connection are not invoiced automatically. To invoice them, use the "Create the invoice" button on the order screen, or the "Create Mzyan invoices" bulk action.

= What about the orders that reached an invoicing status while the plugin was disconnected or deactivated? =

They are not invoiced automatically when you connect or activate it again: connecting to another Mzyan business, for instance, never sends it a batch of invoices. To invoice them, use the "Create Mzyan invoices" bulk action, or the "Create the invoice" button on the order screen.

= Invoices are not created, or they are late. =

The plugin works through Action Scheduler, WooCommerce's background jobs. If DISABLE_WP_CRON is set and your server has no real cron job, these jobs only run when someone opens your site's administration, so invoices wait until then. Set up a real cron job on your server. The Mzyan box of each order shows where it stands.

= I use a staging site, or a copy of my site. =

When the address of the site or its environment type (WP_ENVIRONMENT_TYPE) changes, as on a staging copy, invoicing pauses automatically. A notice on the WooCommerce screens then lets you resume it, if this is your live site. On a copy, disconnect the plugin: with the "Disconnect" button if the key is saved in the settings, or by removing MZYAN_WC_API_KEY from the wp-config.php file of the copy. A copy of your site therefore does not create invoices in your real Mzyan business.

= How are orders matched with Mzyan client records? What about business customers (B2B) and their ICE? =

With the "ICE at checkout" option, the checkout shows an optional ICE field (15 digits). An order with an ICE is invoiced to a company; an order without one, to an individual.

An order goes to an existing Mzyan client record on its own only if it is the record already linked to the customer's account, or if the order says the same thing as the record: for an individual, the same e-mail address, name and address; for a company, the same ICE, company name and e-mail address. Otherwise, an individual gets a new client record, and so does a company whose ICE is not in Mzyan yet.

= Why is an order with an ICE set aside? =

Anyone can type an ICE at checkout. When the ICE of an order is already on a Mzyan client record, but the order comes neither from the customer account linked to that record nor from its e-mail address, the order is set aside and its Mzyan box says why. Check that the order really comes from this company, then click "Confirm the client": the existing client record is used, and the invoice follows your settings. An order is also set aside when its ICE belongs to a client with another company name, to an inactive client, or to a supplier or a prospect; the Mzyan box says what to check.

= Which VAT rates are supported? =

The rates Mzyan accepts, which the plugin reads from Mzyan: in 2026, 0 %, 10 % and 20 %. An order with a line taxed at another rate (14 % or 7 %, for instance) is not invoiced, and the order says why. For lines at 0 %, the invoice shows the exemption reason you choose in the settings, or your business's default reason.

= My prices include tax. Is that a problem? =

No. The invoice uses the amounts WooCommerce calculated, whether your prices include tax or not. Mzyan calculates VAT on prices excluding tax: when this changes the total by a centime or so, the order says so.

If WooCommerce does not calculate taxes, your prices are taken as including VAT, at the VAT rate of the product's Mzyan article or, failing that, your business's default rate. If your business does not charge VAT, invoices are made out without VAT, for the amounts paid.

= When is a payment recorded? =

Once the invoice is issued, and only when WooCommerce considers the order paid (it has a payment date): for cash on delivery, when the order is Completed; for a bank transfer, when you mark the order as paid. A transfer or a direct debit is recorded on the bank account you choose in the settings (by default, your business's default account). Mzyan needs the number and the bank of a cheque or a bill of exchange: these payments are left for you to record in Mzyan, and the order says so.

= What happens when I refund or cancel an order? =

If the invoice is still a draft, it is updated, or deleted if the order is now fully refunded; a draft that someone changed in Mzyan is left as it is, and the order asks you to deduct the refund there. If the invoice is issued, a credit note is created and issued for the refunded items or amount. If the invoice was already paid, Mzyan then shows an overpayment: once you have refunded your customer, record that refund on the invoice in Mzyan. A cancelled order has its draft invoice deleted, or its issued invoice fully credited.

= Can my customers download their invoices? =

Yes, from the order page of My account, if they are logged in. Customers who ordered as guests have no account: to send them their invoice, enable the option that has Mzyan e-mail the issued invoice to the customer.

= Can I check invoices before they are issued? =

Yes. Choose "Left as drafts, to check and issue in Mzyan" in the settings. The plugin then creates draft invoices, and draft credit notes for refunds, and you issue them in Mzyan.

When you issue or delete a draft invoice in Mzyan, the plugin takes it into account within the hour, even if the order does not change: once the invoice is issued, it records the payment of a paid order and has the invoice e-mailed, as set in the settings; a deleted draft is not created again unless you click "Create the invoice".

= My order is in another currency than my Mzyan books. =

An invoice in another currency needs the official exchange rate of its date, which only you can state. The plugin leaves such orders to be invoiced in Mzyan, and says so on the order.

= An order shows an error in the Mzyan box. =

The box gives the reason. Temporary problems (Mzyan unreachable, a timeout) are retried automatically, for up to about a day. For the others, correct the order or your settings and click "Try again now". If the invoice is still a draft, you can also issue it in Mzyan: the plugin takes it into account within the hour. If Mzyan refuses your API key (revoked, expired or limited to other IP addresses) or your Mzyan account is suspended, invoicing pauses, orders wait, and a notice says what to do. Errors are always logged in WooCommerce > Status > Logs, source "mzyan-for-woocommerce", and every exchange too if you enable the debug log. API keys are never logged; e-mail addresses and long numbers (ICE, phone) are masked.

= Does it work with HPOS and the Checkout block? =

Yes, with both, and with the classic order storage and the classic checkout.

= Who is responsible for the content of my invoices? =

You are. The plugin copies your orders into Mzyan as they are; it does not check them against tax rules. Ask your accountant if in doubt.

= What happens when I delete the plugin? =

Deleting the plugin removes its settings, your API key and its scheduled jobs. By default, it keeps the links between your orders and their Mzyan invoices, and between your customers and products and their Mzyan records, and the ICE your customers gave, so that each order still shows its invoice if you install the plugin again. To remove these links and the customers' ICE too, tick "Also delete the links between orders and Mzyan invoices when the plugin is deleted" before deleting it. On a multisite network, customer accounts are shared by all the sites: their ICE and their links to Mzyan client records are removed only if every site that used the plugin ticked this box. Invoices are never deleted from Mzyan.

Deleting the plugin does not revoke your API key: revoke it in Mzyan, under Settings > Integrations, and remove MZYAN_WC_API_KEY from wp-config.php if you defined it there.

= Where can I get support? =

In the support forum of this plugin on WordPress.org, or through [mzyan.com/contact](https://mzyan.com/contact/).

== External services ==

This plugin connects to the Mzyan API (https://api.mzyan.com/v1), a service provided by Mzyan (https://mzyan.com/), to create clients, invoices, credit notes and payments (and, if you allow it, articles) in your Mzyan account, to update or delete the draft invoices it created, to have Mzyan e-mail invoices if you choose to, and to read your business's details, PDFs, draft invoices and stock levels. It cannot work without this service and a Mzyan account.

Nothing is sent before you save your Mzyan API key in WooCommerce > Settings > Integration > Mzyan, or define it in wp-config.php.

Every request carries your API key, which identifies your Mzyan business, and a User-Agent header with the versions of the plugin, WordPress, WooCommerce and PHP. Each request that writes to Mzyan also carries an idempotency key, made of a random identifier of your shop, the name of the step, the id of the order, refund or product concerned (for an order, with a short fingerprint (hash) of its WooCommerce order key; for a refund, with the time it was made) and, for some requests, a short fingerprint (hash) of what is sent, so that Mzyan never creates the same thing twice. Like any connection, it shows your server's IP address to Mzyan. The address of your site is not sent.

What is sent, and when:

* When you save your API key, then at most every 6 hours while the plugin works or its settings are open (15 minutes after a failed attempt), and when you click "Check again" on a notice about a refused key: requests that read your business's details (name, ICE, VAT regime, currency, bank accounts) and Mzyan's reference lists (VAT rates, exemption reasons). When you save the key, the plugin also reads one client, one product and one invoice, to check the key's rights; "Check again" reads one invoice when your business was suspended.
* When an order is invoiced (it reaches a status you chose, or you click "Create the invoice"), and when an order whose invoice is a draft is then paid or completed:
	* to find or create the customer's client record: the ICE (for a business) or the e-mail address (for an individual), to search; for a new record, the billing name or company name, ICE, e-mail address and billing address;
	* if all individuals share one client record: a search for the "Online shop customers" record and, if it does not exist yet, its creation with your shop's country;
	* to link lines to articles: the product SKUs, to search; if you enabled it, for a missing article, the product's name, SKU, regular price and currency, whether that price includes VAT, its VAT rate and type (good or service);
	* to create the invoice: the lines (product name, SKU, quantity, unit price, discount, VAT rate), shipping and fees, the currency, the payment method, the exemption reason for lines at 0 %, and a note (by default "Online order #" and the order number; you can add the order date) that also lists the free items without a regular price;
	* to update the draft invoice before it is issued: its lines, note and exemption reason again if the order or your settings changed since it was created, and today's date as its date of issue (its due date moved accordingly) if it was created on an earlier day;
	* to issue the invoice and, for a paid order, record its payment: the amount, date and method, the transaction id (for a transfer or a direct debit, the order number when there is none), the bank account receiving transfers and direct debits, and a note with the order number and the name of the payment method;
	* reading back the invoices and credit notes created (status, number, amount still due);
	* if you enabled it, to have Mzyan e-mail the invoice: the customer's billing e-mail address.
* When an invoiced order is refunded or cancelled: the refunded lines and amounts, to update the draft invoice or to create and issue the credit note; or a request to delete the draft invoice of a cancelled or fully refunded order. The refund reason is not sent.
* While orders wait on a draft invoice (left as drafts, or waiting for a correction or a confirmation): every hour, requests that read the list of your draft invoices in Mzyan, 100 at a time, to see which ones were issued or deleted there. No order or customer data is sent.
* When you or your customer download an invoice or a credit note: its Mzyan id, to get the PDF.
* If you enable stock updates: every 15 minutes, requests that read the stock levels of your Mzyan articles and, while orders wait on a draft invoice, the list of your draft invoices. No order or customer data is sent.
* The "Open in Mzyan" link of the order screen opens Mzyan (https://app.mzyan.com/) in your browser; the plugin itself sends nothing through it.

Mzyan's terms of use: https://mzyan.com/cgu/
Mzyan's privacy policy: https://mzyan.com/confidentialite/

== Screenshots ==

1. The settings, in WooCommerce > Settings > Integration > Mzyan: the connected Mzyan business, when and how orders are invoiced, and how each payment method is recorded.
2. The Mzyan box of an invoiced and partly refunded order: the issued invoice, its credit note and their PDF, with the order notes.
3. The Mzyan column of the orders list: the invoice number, or where the order stands.
4. My account: the customer downloads the invoice and the credit note of the order.
5. The optional ICE field for business customers, in the Checkout block.
6. An order that cannot be invoiced as it is: no invoice is created in Mzyan, and the Mzyan box says why.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release of Mzyan for WooCommerce.
