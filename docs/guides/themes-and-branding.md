# Themes & Branding

Make PNLCS look like *your* company. Everything here is under
**Setup → Appearance**.

## Pick a theme

PNLCS includes 16 built-in themes: Arctic, Aurora, Coral, Ember, Flavor,
Forest, Midnight, Mint, Neon, Ocean, Panelica, Royal, Slate, Starter, Sunset
and Terra. Install/activate one WordPress-style with a single click; you can switch
any time.

Each theme supports a **dark mode** toggle.

The admin area has a dark theme of its own, separate from the shop's: each staff
member turns it on under their name in the top bar (**Dark Mode**). It is off
until then, whatever the computer prefers, and is remembered per browser. After
an update installed with `git pull`, the entry appears once the assets are
rebuilt.

## Logo, favicon and colors

- Upload your **logo** and **favicon**
- Set your brand **colors** (themes expose their palette as variables)
- These appear across the admin panel, client portal and invoices

## Homepage builder

The public landing page is built from **reorderable sections** — hero, domain
search, hosting plans, features, testimonials, FAQ, call-to-action and more.
Drag to reorder, toggle sections on/off, and edit their content, all from the
Appearance area.

## White-label

Set your own **footer copyright** and company details so the customer-facing
site carries your brand, not ours.

## Custom domain for the portal

Point the domain your customers should use (for example `example.com`) at
your PNLCS server, and set `APP_URL` in `.env` to it. The client area then
lives entirely on your own domain.

To build a theme of your own, see [Themes](../developer/themes.md).
