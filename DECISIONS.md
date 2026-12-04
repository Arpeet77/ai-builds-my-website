# Decisions

## Key choices

**Facts first, wording second.** The pipeline is sources -> facts (each with an exact quote) -> questions -> site. The AI never sees raw pages when writing the site, only confirmed facts.

**Never invent facts, enforced in code, not just in the prompt.**
- A fact is kept only if its quote appears in the source text (digits and emails in the value must be in the quote too).
- Phone, email, address, hours and prices are printed from the facts table by the template. The model cannot change them.
- The model writes only wording (headline, about text, short service blurbs). It is told to write no digits. A guard rejects any digit run, email or URL not present in the facts, retries once, then falls back to plain wording.
- Owner edits are the owner's own words. If they add numbers/emails not in any source, the app warns.

**Ask instead of guess.** Disagreement between sources (phone, email, address, hours), an address outside the stated city, a blocked source, and several same-name businesses all create a question. Conflicting facts are kept off the site until answered. Phone and email can also be answered "show both".

**Same-name businesses.** With no website or listing link, candidates come from OpenStreetMap Nominatim (it returns every outlet with that name, with address) plus Bing results filtered to ones that mention the name. Nothing is used until the owner picks one.

**Scraping blocks.** HTTP 4xx, bot walls, login walls and near-empty JS pages become `blocked` with a plain reason. The owner can paste the text (used only as quoted source text) or skip. Google Maps pages are JS-rendered, so only the place name from the URL is a hint.

**Safety.** Fetching refuses non-http(s) and private/reserved IPs. No keys in the repo; Gemini key comes from `.env`.

**Stack.** Laravel 13, MySQL/MariaDB, Blade + plain CSS (no build step), Gemini 2.5 Flash through the REST API, `smalot/pdfparser` for PDFs. Synchronous pipeline (no queue) to keep setup to one command; a run takes 10 to 40 seconds.

**Publishing.** "Public URL" is `/s/{slug}` on the app's own host, rendered from the stored sections and facts. Unpublish is one click.

## What I cut

- Auth and multi-user accounts (single-owner demo).
- Queue workers and progress streaming (pipeline runs inside the request).
- OCR of scanned PDFs and images, and image understanding. Photos are kept and shown in a gallery only.
- Reading Google Business profiles beyond the name (needs the Places API and a key). Instagram/Facebook content is owner-pasted when blocked.
- Custom domains, hosting per site, themes beyond four colour presets, drag-and-drop layout.
- Fuzzy hours normalisation (hours conflicts compare as text).
- Following more than 3 extra pages per website.

## What's next

1. Google Places API (official, keyed) for listing data instead of owner-pasted text.
2. Background queue with live progress, and retries for flaky sites.
3. Per-field "why am I seeing this" links on the published site for owner review.
4. Structured hours parsing and a duplicate-business confidence score using address + category + distance.
5. Auth, per-owner projects, custom domains.
