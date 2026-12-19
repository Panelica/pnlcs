# Product Feed

The **Product Feed** addon publishes your store catalogue as JSON, so your website can show the same prices,
options and addons the order form charges, without copying them by hand.

## Turn it on

1. Go to **Extensions → Manage extensions**, find **Product Feed** and activate it.
2. Open it. The page shows the feed address and the address of each published group.

The feed is at `https://<your PNLCS>/feed/products.json`. It needs no login: it shows only what anyone can already
see in the store.

## What it contains

- the groups you publish, each with its name, slug, headline and tagline;
- their products that are neither hidden nor retired: name, slug, description (as written and as HTML), whether tax
  applies, the order link, and the price and setup fee of each billing cycle the product is sold on;
- `priced_by_options`: true when the options make the price, so a price of 0 is not a free product;
- the product's configurable options and their values that are not hidden, priced on the product's cycles (a value
  not sold on a cycle has no price for it);
- the product addons offered with it, priced the same way.

Prices are in the default currency, the one the store sells in, as you entered them (before tax).

## Parameters

| Parameter | Example | Effect |
| --- | --- | --- |
| `group` | `?group=backup` | only that group |
| `product` | `?product=backup-500` | only that product |
| `lang` | `?lang=it` | descriptions in that language, order links that open the store in it |

## Settings

- **Groups to publish**: group slugs, separated by commas. Empty publishes every group the store lists. A hidden
  group can be published by naming it here, for a landing page that is not in the store menu.
- **Websites allowed to read it from the browser**: one address per line (`https://www.example.com`), or `*`.
  Needed only when JavaScript on another domain reads the feed. A site that reads it on its server, or when its
  pages are built, needs nothing here.
- **Cache (minutes)**: how long an answer is kept, 10 by default. A price change shows in the feed after this time.
  `0` turns the cache off.

The feed answers at most 60 requests a minute from the same address.

## Using it on a website

The simplest and most robust way is to read the feed when the site is built, and write the prices into the pages:
the site stays fast and keeps working if PNLCS is unreachable. Build again after a price change, or every night.

```sh
curl -s 'https://billing.example.com/feed/products.json?group=backup&lang=en' -o products.json
```
