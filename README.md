# AI Builds My Website

A Laravel + MySQL app. A business owner gives what they have (name + city, social links, a Google Business link, PDFs / price lists / photos). The app reads it, searches for matching businesses, extracts facts, asks about anything unclear, uses AI to write the site, lets the owner edit / regenerate a section, and publishes it at a public URL (`/s/{slug}`).

**Golden rule: never invent facts. If unsure, ask the user.** See [DECISIONS.md](DECISIONS.md) for how that is enforced.

## How it works

1. **Inputs**: business name, city, website/social links, Google Maps/Business link, files (PDF, TXT/CSV/MD, photos).
2. **Read**: websites (plus up to 3 about/contact/menu pages), PDFs (`smalot/pdfparser`), text files. Social sites and JS-only pages that block scraping are marked `blocked`, never guessed.
3. **Search**: with no website/listing given, the app searches OpenStreetMap (Nominatim) and Bing results filtered by name. Several matches means a question ("which one is yours?").
4. **Extract facts**: rules (JSON-LD, `tel:`/`mailto:` links, labelled lines, price lines) plus Gemini. Every fact stores an exact quote from its source. Facts whose quote is not really in the source are dropped.
5. **Questions**: sources disagree (two phones), address outside the city, a blocked source, a missing phone/email/address, several same-name businesses. The owner answers by choosing an option or typing the right value. Unanswered conflicts stay off the site.
6. **Generate**: Gemini writes hero, about and service blurbs from confirmed facts only. Contact details, hours and prices are printed straight from the facts table. A guard rejects copy containing numbers, emails or links that no fact supports, retries once, then falls back to plain wording.
7. **Edit / regenerate / publish**: edit any section, regenerate one section with an instruction, publish or unpublish. Section versions are stored.
8. Everything (projects, sources, facts, questions, sections, versions) is stored in MySQL.

## Run it

Requirements: PHP 8.3+, Composer, MySQL 8 / MariaDB 10.6+.

```bash
composer install
cp .env.example .env
php artisan key:generate
# create the database and user from .env, then:
php artisan migrate
php artisan serve
```

Open http://127.0.0.1:8000. Add `GEMINI_API_KEY` to `.env` for AI wording (free key at https://aistudio.google.com/apikey). Without a key the app still runs in no-AI mode.

No API keys are in this repo. `.env` is git-ignored.

## Tests

```bash
php artisan test
```

Covers the invention guard, quote verification, conflict questions, SSRF protection and publishing.

## Demo data

`sample-data/theobroma-price-list-DEMO.pdf` is a **synthetic** price list with a made-up phone number, used only to demonstrate a source conflict. It is not real business data.
