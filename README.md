# seaserviceint.com

Website for SeaServe Int., a maritime services company in Chittagong,
Bangladesh — shipping agency, ship supply, crew change, repair and survey
support at Bangladeshi ports.

Built with [Astro](https://astro.build) 7 and Tailwind 4. Static output, deployed to
a VPS; `public/submit.php` handles the forms there.

## Running locally

```bash
npm install
npm run dev      # http://localhost:4321
npm run build    # type-check + build to dist/
npm run preview  # serve the built output
```

Requires Node 22.12 or newer.

## How it's organised

```
src/
  data/           content lives here, not in markup
    company.ts    contact details, trust claims, drafted copy
    services.ts   all 9 services — drives the 9 service pages
    gallery.ts    gallery items and filter categories
    plates.ts     placeholder-image config and the photo swap point
  components/     Header, Footer, Plate, Form, cards, primitives
  layouts/        BaseLayout — head, SEO, JSON-LD, header/footer
  pages/          one file per route; services/[slug].astro makes 9
  styles/         global.css — design tokens in Tailwind's @theme block
```

17 pages build from this: 15 public routes, plus `/thank-you` and `/404`.

**Adding a service** means adding an entry to `src/data/services.ts`. No
markup needed — the page, nav dropdown, footer list, sitemap entry and
related-service cards all follow from the data. A typo in a `related` slug
fails the build rather than producing a dead link.

## Design tokens

Brand colors, fonts and radii are declared once in the `@theme` block of
`src/styles/global.css`. There is no `tailwind.config.js` — Tailwind 4 is
CSS-first. If one appears, Tailwind 3 was installed by mistake.

Two contrast constraints are binding, both measured:

- **Teal on a pale background is 4.33:1 and fails WCAG AA.** Use
  `text-teal-dark` for teal text on `bg-pale`.
- **Aqua on white is 2.11:1.** Aqua is for rules, accents, card borders and
  focus rings, and for text on navy (6.90:1) — never text on light.

## Forms

Three forms: `quick-inquiry` (service page sidebars), `contact`, and
`service-request`. Each posts to `public/submit.php`, carries a hidden
honeypot, and lands on `/thank-you`.

**Forms do not send locally** — they need PHP, which `npm run dev` does not run.

Validation is progressive: `required` and `type="email"` give native
validation with JavaScript off, and JS layers on per-field messages, an error
summary and `aria-invalid`. Conditional fields (crew, supply, spares) are
present in the HTML for every service and merely revealed by JS — injecting
them would break the form without JS.

## Before this site is finished

These are tracked in the spec at
`docs/superpowers/specs/2026-10-14-seaserve-website-design.md` §15.

1. **Photography.** Every image is a generated SVG illustration. Real photos
   drop in by uncommenting entries in `src/data/plates.ts` — one line per
   image, no markup changes, and they can be swapped one at a time.
2. **Trust strip claims.** 24/7/365 availability and a 30-minute response
   time are in `src/data/company.ts` under `TRUST`, flagged unverified. They
   are operational promises; confirm SeaServe can meet them, correct the
   values, or remove `<TrustStrip />` from `src/pages/index.astro`.
3. **Drafted copy.** Mission, values and company history in the `DRAFTED`
   block of `src/data/company.ts` were written for this build, not supplied by
   the client. No certifications, client names, vessel counts or team
   biographies were invented.
4. **Four undescribed services.** Spares, husbandry, export/import and marine
   survey carry `needsConfirmation: true` and show a general enquiry prompt.
   Add real scope and clear the flag.
5. **Contact details.** Taken from the live seaservint.com; worth confirming
   the address, phone and fax are current.
6. **Map coordinates.** `LocalBusiness` structured data omits `geo` rather
   than guessing. Add lat/lng in `BaseLayout.astro` when known.

## Deploying

Every push to `main` (including a merged pull request) builds the site and
uploads `dist/` to the VPS web root: `.github/workflows/deploy.yml`.

- Needs the repository secrets `SSH_HOST`, `SSH_KEY` and `SSH_KNOWN_HOSTS`.
- Roll back by reverting the commit on `main`.
- The upload never deletes. Remove a retired page from the server by hand.
- Certificates past `validUntil` are dropped at build time, so update the
  dates and PDFs in `src/data/company.ts` when they are renewed.

## Contributing

Clone over SSH:

```bash
git clone git@github.com:Orbeen/seaserviceint.com.git
```

Pushes to `main` deploy to the live site. Run `npm run build` before
pushing — it type-checks, and the build fails on a bad `related` slug in
`src/data/services.ts` rather than shipping a dead link.
