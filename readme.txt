=== Polite Reminder ===
Contributors: politereminder
Tags: invoices, estimates, quotes, billing, payments
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Estimates, invoices and payments for WordPress, with a PDF and a link for every document.

== Description ==

Polite Reminder lets you write estimates and invoices in WordPress, send them to your clients, and keep track of what you're owed.

Your clients get a link to each document. They can read it on any device, download the PDF, and accept or decline an estimate online. You see when they've opened it.

Everything is kept in the plugin's own database tables, not as posts, so lists, totals and searches stay fast however many documents you have.

= What's included =

* Estimates and invoices, with tax and discounts per line
* Client records, with more than one person to email for each client
* A PDF of every document
* A shareable link for every document, which your client can accept or decline online
* Email notifications, with templates you can edit
* Payments recorded by hand, in full or in part
* Payment reminders you send when you choose
* Attachments on documents
* Password protection for a document's link
* Your logo and business details on every document and email
* Your own colours and fonts, set in the WordPress Customizer
* Importing from Sprout Invoices, Sliced Invoices, GetPaid, Jetpack CRM and CSV files
* Exports of your clients, estimates, invoices and payments as CSV files
* A dashboard showing what's overdue, what's due soon and what's been paid

= Paid plans =

Polite Reminder Pro adds card payments through Stripe, PayPal, automatic payment reminders, recurring invoices, credit notes, a client area, reports and more. See [the plans](https://polite-reminder.com/pricing).

== Installation ==

1. In WordPress, go to **Plugins › Add New Plugin** and search for Polite Reminder.
2. Click **Install Now**, then **Activate**.
3. Follow **Getting started** to add your business details and logo.

You can also upload the plugin's zip file from **Plugins › Add New Plugin › Upload Plugin**.

== Frequently Asked Questions ==

= Where are my documents kept? =

In your WordPress database, in tables of their own. Nothing is stored anywhere else.

= Does it send email itself? =

It uses WordPress's own mail, so it sends however your site sends email. If your site's email isn't reliable, an SMTP plugin will fix it.

= Can my clients pay online? =

Card and PayPal payments are part of Polite Reminder Pro. With the free plugin you record payments yourself when they arrive.

= Can I move from another invoicing plugin? =

Yes. **Polite Reminder › Tools › Import** reads Sprout Invoices, Sliced Invoices, GetPaid and Jetpack CRM straight from your database, and CSV files from anything else. You can check what will be imported first, and undo it afterwards.

= What happens to my data if I delete the plugin? =

It stays, unless you tick **Delete all data** under **Tools › Delete Data** before deleting the plugin.

== Screenshots ==

1. The dashboard: what's overdue, what's due soon and what you've been paid.
2. Writing an invoice.
3. The invoice as your client sees it, from the link in their email.
4. The same invoice on a phone.
5. The email your client gets.

== External services ==

The plugin works without contacting any outside service. Nothing is sent from your site by the plugin itself. Its settings screens have links that open polite-reminder.com, the plugin's own site, in your browser:

* **Opening a support ticket.** **Settings › Support › Open a support ticket** opens polite-reminder.com with your site's address and the WordPress, PHP and plugin versions filled in. Nothing is sent until you submit the form there.
* **Plain links.** Getting Started, Support and Licensing link to the site's home page, its pricing page and your account there, and Support has an email link. These carry no information about your site.

polite-reminder.com's [terms](https://polite-reminder.com/terms) and [privacy policy](https://polite-reminder.com/privacy).

== Changelog ==

= 1.0.1 =

* Added password protection for a document's link.
* Security fixes: every form checks its nonce and permission, and everything shown is escaped.

= 1.0.0 =

First public release.
