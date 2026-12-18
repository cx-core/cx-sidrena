# Cx-sidrena

A WordPress and WooCommerce plugin for Croatian shops. It shows the *bazna cijena* (also called *sidrena cijena*) next
to a product's price and the lowest price in the 30 days before a sale, and publishes the shop's public price list
with its archive.

It follows the Croatian Consumer Protection Act (Zakon o zaštiti potrošača, NN 19/22, 59/23 and 59/26), the Pravilnik
o isticanju bazne cijene proizvoda and the Pravilnik o načinu objave cjenika proizvoda (both NN 132/2026). When they
change, we adapt the plugin.

## Responsibility

Cx-sidrena helps a merchant display prices and publish a price list. It is not legal advice. The merchant remains
solely responsible for the accuracy of every price the shop displays, including the bazna cijena and the lowest price
in the 30 days before a sale, and for the shop's compliance with the regulations in force. Defaults follow the Act and
the rules in force on the release date; check them before relying on the defaults.

This program is free software, distributed under the GNU General Public License v2 or later, WITHOUT ANY WARRANTY;
without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.

## What the customer sees

- Under the price, the line `Bazna cijena na 10.9.2026.: 8,50 €`, on the product page, on product cards and in the
  product blocks. It is shown also when it equals the price, and it is never struck. The label is a setting.
- On a sale: the regular price struck and the sale price, then *Najniža cijena u 30 dana prije sniženja*, then the
  bazna line. The lowest price is fixed when the sale starts and stays while it lasts.
- A variable product shows the range of its variations' bazna cijene until a size is chosen, then that size's line.
- The cart and checkout show one price per item, without the bazna cijena and the lowest price.
- A small *Cjenik* link at the bottom of every page, once the first price list is published (a switch in Settings →
  Basic).

## What the shop owner gets

*WooCommerce → Cx-sidrena* has three tabs: Status, Price list and Settings. Import opens from Status, from Price
list and from Settings → Advanced → Tools; the setup guide opens by itself on a new install, and again from Tools.
Without WooCommerce, Cx-sidrena has a menu of its own with Price list and Settings.

- **Status** (Stanje): the one thing to do now, and *What the law asks of your shop* (Što zakon traži od vaše
  trgovine), one row for each thing the law asks, each with its button. *Fix the products* (Popravi) sets a missing
  bazna cijena, with your click as the confirmation.
- **Price list** (Cjenik): the public price list, the places of sale, additional items and services, a price list
  from your till's file, and the archive.
- **Settings** (Postavke): Basic (the shop and its OIB, the dates of the bazna cijena per category with WooCommerce,
  the Cjenik link, notifications), Appearance (the bazna line and sales, with a preview) and Advanced (file format,
  tools, system).
- **Import** (Uvoz): bazna cijene from a CSV file, and a place's price list from a file. You see a preview of every
  change first, and nothing is written until you confirm.
- **Setup guide** (Vodič za postavljanje) on a new install.

On each product and variation the bazna cijena is a read-only line with its date and source; *Change* (Promijeni)
records who changed it and why. Every change of a product's prices is kept in its price history.

## Public price list

- `/sidrena-cijena.xml` (or `.csv`) for the webshop's goods and `/sidrena-cijena-usluge.xml` (or `.csv`) for its
  services. Another place of sale adds its label: `/sidrena-cijena-<label>.xml`, `/sidrena-cijena-usluge-<label>.xml`,
  and its page `/sidrena-cjenik/<label>/`. The columns are those of the Pravilnik o načinu objave cjenika proizvoda
  (NN 132/2026, art. 3).
- The page `/sidrena-cjenik/`, the archive `/arhiva-sidrene-cijene/`, the shortcodes `[sidrena-cjenik]` and
  `[sidrena-arhiva]`, and the blocks *Price list* and *Price list archive*.
- It is rebuilt about a minute after a change of price, sale or stock, and every morning after 00:05 Croatian time.
- Every published file is kept in the archive under its legal name. A replaced price list stays public for 15 days,
  then leaves public reach and is kept for 4 years by default.

## Requirements

- WordPress 6.2 or later and PHP 7.4 or later.
- WooCommerce 7.9 or later, tested up to 11.3. Cx-sidrena also works without WooCommerce, with a price list you enter
  or import yourself.
- A real cron job on the server. WordPress cron runs only when someone visits the site, so without it the morning
  price list waits for the first visit. See *Server cron* in `readme.txt`.

The automated tests run on WordPress 6.9 with WooCommerce 10.8 and WordPress 7.1 with WooCommerce 11.3, each on PHP 7.4
and 8.4, and on WordPress 6.2 with WooCommerce 7.9 on PHP 8.3.

## Installation

1. Download `cx-sidrena.zip` from the latest [release](https://github.com/cx-core/cx-sidrena/releases/latest).
   Do not use GitHub's *Download ZIP* or the source code archives: only the zip attached to a release is the tested
   build.
2. In WordPress, go to *Plugins → Add New Plugin → Upload Plugin*, choose the zip and activate it.
3. Open *WooCommerce → Cx-sidrena*. On a new install the setup guide opens. A shop that updates from an earlier
   Cx-sidrena, or moves over from the previous plugin, goes straight to Status.
4. Set up the server cron (see *Requirements*; your host can do it for you).
5. Open *Status* (Stanje) and do what it asks.

## Moving from the previous plugin

Install and activate Cx-sidrena next to the previous plugin. It copies that plugin's settings and its price list and
archive files under its own name, switches it and its add-on off, and shows on Status what it did. The bazna cijena,
its date and the price history are the same fields on each product and stay where they are, and the public addresses
keep working. The previous plugin's own data is left as it was, so you can go back: deactivate Cx-sidrena and activate
the previous plugin again.

## Updates

Cx-sidrena updates itself only from the published releases of this repository, with the release's own
`cx-sidrena.zip`, never from wordpress.org. Commits, tags, drafts and pre-releases never reach a shop. To update by hand
instead, add `define( 'CX_SIDRENA_AUTO_UPDATE', false );` to `wp-config.php`. Settings → Advanced → System and
`wp cx-sidrena check` say how the plugin is updated on each site.

Before going back to 0.4.x, run `wp cx-sidrena downgrade-check` (see *Going back to 0.4.x* in `readme.txt`).

## Removing

Deleting Cx-sidrena in *Plugins* removes its settings, the live price lists and its scheduled tasks.
`wp cx-sidrena purge` does the same, after asking. Neither ever removes the bazna cijena, its dates and sources on
products, the price history and confirmations, or the archive of published price lists: they are the shop's record of
the prices it published.

## WP-CLI

| command | what it does |
|---|---|
| `wp cx-sidrena status` | how many products have a bazna cijena |
| `wp cx-sidrena check` | what is not in order, the price list and how the plugin is updated; exit code 1 when something needs fixing |
| `wp cx-sidrena fill` | the bazna cijena from the regular price where it is missing, with `--confirmed-by=<name>`; without it, only counts |
| `wp cx-sidrena import <file>` | the same import as the Import screen |
| `wp cx-sidrena export-bazna` | the bazna cijene in the shape `import` reads back |
| `wp cx-sidrena history <id\|sku>` | the price history of a product |
| `wp cx-sidrena n30 on\|off\|status` | shows or hides the lowest price line |
| `wp cx-sidrena archive` | the archive of published price lists |
| `wp cx-sidrena downgrade-check` | before going back to 0.4.x |
| `wp cx-sidrena purge` | see *Removing* |

`wp help cx-sidrena` lists every command.

## For theme developers

- `[sidrena-cijena]`, `[sidrena-cijena id="123"]`: the bazna line of a product; `prikaz="redovna"`, `"akcijska"` or
  `"sidrena"` prints only that amount.
- `do_action( 'sidrena_cijena' );` or `sidrena_cijena( $product );` in a template.
- The filter `sidrena_cijena_price_to_display`, for shops that compute VAT outside WooCommerce Tax.
- CSS classes: `.sidrena-cijena` (the bazna line) and `.bazna-najniza30` (the lowest price line).

Showing the price list in your own theme, page builders and every CSS class are in the FAQ of `readme.txt`.

## Reporting bugs and suggesting features

- Bugs and feature requests go to [GitHub Issues](https://github.com/cx-core/cx-sidrena/issues/new/choose). Please
  include the versions of Cx-sidrena, WordPress, WooCommerce and PHP, and the theme.
- Without a GitHub account, you can write to sidrena@cx-core.com instead.
- **Security vulnerabilities:** do not open a public issue. Report them privately to sidrena@cx-core.com.

## Acknowledgements

Cx-sidrena began in 2026 as a fork of [MJDD Sidrena i bazna cijena](https://mjdd.hr) by Jure Zadravec (GPL-2.0-or-later). Releases up to 0.4.3 contain its code; since 0.5.0 the code is written anew. Its approach to the bazna cijena and the public price list shaped this plugin, and we thank its author for it.

## License

GPL-2.0-or-later, see [`license.txt`](license.txt).

Copyright (C) 2026 Hrvoje Puzin.
