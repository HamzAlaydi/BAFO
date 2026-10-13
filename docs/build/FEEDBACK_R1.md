# BAFO client feedback, round 1: binding plan

Status: **binding** for the three engineers who implement round 1 in parallel:

- **A**: API, ops panel, mail and seeds (`apps/api`).
- **B**: web (`apps/web`).
- **C**: mobile (`apps/mobile`).

This file sits beside `BRIEF.md`, `ARCHITECTURE.md`, `API.md`, `SCREENS.md`, `CONVENTIONS.md` and `RELEASE_SCOPE.md`. **Where it contradicts them, this file wins.** §21 lists what the architect must fold back into those files. Three things keep their usual precedence:

- the glossary in BRIEF.md;
- the rule that every string is in AR and EN;
- the rule "hide behind flags, never delete" in RELEASE_SCOPE.md §0.

The source is the client PM's round-1 feedback on the hosted demo, translated from Arabic. Item numbers are the client's.

## 0. Ground rules for this round

| Rule | Value |
|---|---|
| Migrations | New files dated **`2026_10_14_`**, with `HHMMSS` in the module's range (ARCHITECTURE §3.5). Never edit an existing migration. |
| Dev database | Do **not** reset `bafo`. Apply changes with `php artisan migrate`, then `php artisan db:seed` (the reference seeders are idempotent), then `php artisan demo:ensure` (extended in §19.3). |
| API tests | Only through `scripts/test-api.sh <suffix> [pest args]`. Each engineer uses their own suffix, e.g. `r1a`. |
| Web checks | `pnpm --dir apps/web lint && pnpm --dir apps/web typecheck && pnpm --dir apps/web test && pnpm --dir apps/web build` |
| Mobile checks | `cd apps/mobile && JAVA_HOME="/Applications/Android Studio.app/Contents/jbr/Contents/Home" flutter analyze && flutter test` |
| Commits | None. The lead reviews and commits. |
| Strings | Every new string exists in AR and EN: web `i18n/locales/{ar,en}.json`, mobile ARB, API `lang/{ar,en}/<module>.php`. The AR copy in this file is final wording. EN is final unless marked "draft". |
| Brand | Logo chevrons come from `assets/brand/02_logo_files/vector-source/icon_master.svg`. Colours come from `bafo_colors.json`. Fonts are IBM Plex Sans Arabic and Inter. "Black" means the brand charcoal `#14161B` / `#1C1F26`, never `#000`. |
| Contract-first | B and C build against the shapes in this file using fixtures (`apps/web/tests/fixtures/api.ts`, mobile captured fixtures) **before** A lands the endpoints. A shape change after day 1 goes through the lead, who amends this file. |

---

## 1. Item index

Priorities:

- **P0**: fixes trust or fairness, or a visible defect the client reported. Ships first.
- **P1**: new capability the client asked for. Ships in the same round, after P0.

| # | Client ask (short) | Decision (one line) | P | Owners | Spec |
|---|---|---|---|---|---|
| Q0 | Hide competitors' prices | Yes. "Show competitors' prices" is a plain switch in the rules step, **off** by default (`rules.show_prices`). | P0 | A B C | §5.3 |
| 1 | Invitation hidden from a supplier without a plan | The invitation always shows, with `access.state = plan_required` and a server-chosen CTA (start trial or subscribe). We also harden invitation binding and add a Home alert, a guest landing hint and a push suffix. | P0 | A B C | §7.1 |
| 2 | Edit after publish; the "timing changes" sentence | The sentence goes into every rules summary, the join dialog and the invitation e-mail. Edit is prominent while scheduled or live. Rules stay locked after publish (fairness). Participants **and invitees** are notified. | P0 | A B C | §8 |
| 3 | Direction chip glyph | Tender uses the logo's **green down chevron**; auction uses the logo's **red up chevron**. | P0 | B C | §13.1 |
| 4 | Extend after publish | `extend_competition` becomes core. Extend works while **scheduled or live**, on web and mobile. | P0 | A B C | §8.2 |
| 5 | Join any time until close | The invitation cutoff now equals the **effective close**, and it moves with every extension. | P0 | A B C | §7.2 |
| 7 | «بلا حد أدنى» → «بدون حد أدنى» | Copy change. | P0 | B | §13.3 |
| 8 | Sounds and vibration on lead changes | The server sends per-recipient `last_change.signal` values. Clients play synthesised sounds, vibrate on mobile and show an in-room toast. | P1 (payload P0) | A B C | §6 |
| 9 | Issuer blind until close | New rule `issuer_live_visibility = blind_until_close` (default, the only option in core). Amounts, ranking, identities and the leader are revealed at close. During live the issuer sees counts, activity and improved / not-improved signals. | P0 | A B C | §5 |
| 10 & 23 | Supplier book with specialties | `vendor_directory` becomes core in a simplified form. Adds free tags plus platform categories, filter by tag or category, and "invite this group" in one click. | P1 | A B C | §10 |
| 11 | What participants see | A simple card: full rank / whether leading / nothing, plus the prices switch. It maps to `rank_visibility` and `show_prices`. New rule R22. | P0 | A B C | §5.3 |
| 12 | Q&A room | Open from publish until `qa_closes_at` (default: the close). Invitees can ask. Questions are private until answered publicly. Askers stay anonymous to others. Only the owner or admin sets the closing date. | P0 | A B C | §9 |
| 13 | Logo chevrons next to prices | Best price: green chevron. Other prices: red chevron. The chevron points down in tenders and up in auctions for the best price. | P0 | B C (A for PDF) | §13.2 |
| 14 | Report charts and alternative views | New `GET …/report/data`. Web views: summary table, bar chart and timeline, all inline SVG with no library. The PDF gets a chart section. Mobile gets the table and bars. | P1 | A B C | §15 |
| 15 | Minimum participants = 2 | R13 becomes 2–50. The "simple" presets move from 1 to 2. Data fix and copy. | P0 | A B C | §13.5 |
| 16 | Plan feature list (+ forward auctions) | The six AR/EN lines appear on every plan. Landing and plans pages show the full list. | P1 | A B | §11.1 |
| 17a | Enterprise plan + RFQ form | A contact-only `enterprise` plan, the public `/enterprise` form, an `enterprise_leads` table, a confirmation e-mail and a "Leads" ops item in core. The AI assistant is **later** (CONTRACT-GAP). | P1 | A B | §11.2 |
| 17b | «تعديل العناوين» → «بريد إلكتروني» | The e-mail tab of the invite picker is renamed (web and mobile). | P0 | B C | §13.3 |
| 18 | Invitation e-mails not received | SMTP is set through env (including `MAIL_ENCRYPTION`). The hosted host blocks the standard SMTP ports, so we use a port-2525 provider (§12.2). Adds the `mail:test` command and `/dev/mail-previews`, which is non-production and gated by `DEMO_MAIL_PREVIEW`. | P0 | A | §12 |
| 19 | Invitation e-mail content | Three variants: subscriber, non-subscriber and sponsored. Each carries the full details block and its CTA. | P0 | A | §12.4 |
| 20 | Light / dark / system | `dark_mode` becomes core on web and on mobile. Mobile gains an Appearance setting. | P1 | B C | §13.4 |
| 21 | Pull suppliers from "Forsa" | Research only. There is no public API or export. The path is a CSV/XLSX import into the supplier book (new core flag `supplier_import`). | P1 | A B | §17 |
| 22 | Issuer pays suppliers' subscription | `sponsorship` becomes core: a simple "cover participation fees for invitees" switch. | P0 | A B | §14 |
| Extra | Tagline at the top | «أفضل عرض نهائي» moves into the landing header and the hero eyebrow, the auth layout (already) and the mobile welcome screen. | P0 | B C | §13.6 |

---

## 2. Decisions (D-R1-xx)

Each decision is binding for this round. The ones the client may want to revisit are repeated in §22.

| ID | Decision | Rationale |
|---|---|---|
| D-R1-01 | During live, the issuer is **blind** by default and in core he has no other option. The `live` view (as before) is a `full`-scope option behind `advanced_rules`. | Item 9 ("as it was in the old version"). |
| D-R1-02 | Blind hides **who offered what and when**. The live ranking is empty, the offer log is anonymous, there is no leader and no amounts. The invitation list (who was invited, who joined) stays visible, because the issuer needs it to manage invitations. | "Identities" in item 9 means identities linked to offers or ranking. Joining is not bidding. |
| D-R1-03 | Prices are revealed only when `closed_at` is set (the competition reached `closed`). A competition **cancelled while live stays blind forever** in the app. Platform admins still see everything in `/admin`. | It prevents cancel-to-peek. |
| D-R1-04 | `show_prices = true` requires `rank_visibility ∈ {leading_flag, full}` (new rule R22). | With "nothing" plus prices, a participant could infer whether they lead by comparing the leading price with their own. |
| D-R1-05 | The invitation cutoff equals `effective_close_at` and follows every extension (auto, manual, admin). A final pricing window (full scope) no longer cuts invitations. The setting `competitions.invite_cutoff_minutes` defaults to `0`. | Item 5. |
| D-R1-06 | Rules (prices, step, visibility, auto-extend) stay **locked after publish**. Editable while scheduled: title, description, category, region, schedule, attachments (add and remove), extend. Editable while live: title, description, add attachments (addenda), extend. | Fairness. All offers must compete under the same published rules. |
| D-R1-07 | A Q&A question is **private** (issuer plus the asker's organisation) until the issuer answers it publicly. The issuer chooses public or private per answer and can publish later. In a public thread the asker shows as «أحد المتنافسين» with no alias and no name. | Item 12 asks for both "anonymous" and "publicly or privately". Private-by-default avoids leaking questions before moderation. |
| D-R1-08 | `qa_closes_at` = null means "follow the effective close". The owner or admin may set any time later than now and up to `effective_close_at + 14 days`. | Item 12: "until a date chosen by the issuer, default until close". The post-close window allows award clarifications. |
| D-R1-09 | Live sounds are **synthesised in-repo** (no third-party audio, no licence risk). They are on by default, with one mute switch per device. Mobile adds haptics. Sounds play only for snapshots the client actually applies (`v > lastAppliedV`) and never for REST resync snapshots. | Item 8. |
| D-R1-10 | The direction chip uses the logo's green-down chevron (tender) and red-up chevron (auction). Prices use a green chevron for the best price and a red one for the others, with the shape pointing the winning way. | Items 3 and 13 as written. Text and shape are never dropped, so colour is never the only signal (a11y). |
| D-R1-11 | The `enterprise` plan is contact-only. It is always listed (in both scopes) and cannot be checked out. | Item 17a. |
| D-R1-12 | Theme is a per-device preference: web cookie `bafo_theme`, mobile `PreferencesStore`. The default is `system`. There is no server field. | Item 20. Nothing needs to sync between devices. |
| D-R1-13 | Organisations get `sponsorship_enabled = true` by default (column default plus a backfill). Ops can still switch it off per organisation. `auction_enabled` **stays** a per-organisation regulatory guardrail (R5 §14), default off. | Item 22 must be visible. Auctions carry regulatory constraints (§22 open point). |
| D-R1-14 | The hosted demo sends mail through an SMTP provider on **port 2525** (Brevo or Mailgun), or 2587/2465 for Resend. Render's free plan drops outbound 25, 465 and 587. Gmail (465/587 only) works locally or on a paid instance. | Item 18. See §12.2. |
| D-R1-15 | Offer amounts never appear in push or e-mail (ARCHITECTURE §11.1). The invitation e-mail may show the **start price** and the **minimum step**: they are published competition rules, already disclosed in the teaser. | Item 19 asks for "key rules". |
| D-R1-16 | Vouchers from unused sponsored passes are redeemable in core even though `coupons` stays off. The checkout accepts a `coupon_code` that resolves to a voucher owned by the caller's organisation. Campaign coupons stay 404 `feature_disabled`. | Sponsorship is now core. Without this, the voucher would be unusable. |

---

## 3. Release-scope changes (RELEASE_SCOPE §1.3 amended)

| Flag | core (was → now) | full | New derivation | Applies to | Notes |
|---|---|---|---|---|---|
| `vendor_directory` | false → **true** | true | `true` | api, web, mobile | The **simplified** supplier book (§10). Blocking, VAT number, `name_en` and external refs stay hidden unless `integrations_api` is on. |
| `sponsorship` | false → **`sp`** | `sp` | `settings sponsorship.enabled` (default true) | api, web, mobile | Core shows the single switch (mode `all` ↔ `none`). Mode `selected` and `max_passes` need `advanced_rules` (422 `errors.feature_disabled_field`). |
| `dark_mode` | false → **true** | true | `true` | web, **mobile** (new) | §13.4. |
| `extend_competition` | false → **true** | true | `true` | api, web, **mobile** (new) | Also for `scheduled` (§8.2). |
| `qa_comments` | true | true | `true` | api, web, mobile | Unchanged value, new semantics (§9). |
| `supplier_import` (**new, 23rd case**, appended last) | – → **true** | true | `true` | api, web | Vendor CSV/XLSX import from the supplier book (§10.4). It is independent of `csv_import_export`, which stays false in core. |
| `advanced_rules` | false | true | unchanged | api, web | Also gates `rules.issuer_live_visibility = live`, sponsorship mode `selected` and `max_passes`. |
| `coupons` | false | true | unchanged | api, web | Exception D-R1-16 (vouchers). |

Consequences:

- `features.flags` now holds **23 keys**, in the §1.3 order with `supplier_import` last. Update the web `FeatureFlag` union, the mobile `enum Feature` (`supplierImport`) and the tests that assert exactly 22.
- `tests/Feature/Platform/ReleaseScopeTest.php` asserts the new core values above.
- `permissions.can_extend` is now true in core (scheduled or live, plus `competitions.manage`), and `permissions.can_manage_sponsorship` follows `sp`.
- RELEASE_SCOPE §4.1 (mobile core table):
  - the Extend row moves to core (M63, §8.2);
  - the theme row now reads "light / dark / system (Account → Appearance)";
  - sponsorship counters show in core.
- RELEASE_SCOPE §5 (web nav): `vendors` is shown in core (the gate stays `vendor_directory`, which is now true).
- RELEASE_SCOPE §11 (ops panel): see §16.

---

## 4. Data model (all new migrations)

| File | Module (range) | Change |
|---|---|---|
| `2026_10_14_000210_enable_sponsorship_feature_by_default.php` | Identity (02xx) | `organizations.sponsorship_enabled` default → `true`; `UPDATE organizations SET sponsorship_enabled = true`. Down: default false (no data revert). |
| `2026_10_14_000310_create_vendor_tags_table.php` | Integrations (03xx) | `vendor_tags`: `id`, `public_id` (ULID, unique), `organization_id` fk→organizations cascade, `name` str(60), ts. Unique index on `(organization_id, lower(name))` (raw SQL expression index). Index on `organization_id`. |
| `2026_10_14_000311_create_vendor_tag_table.php` | Integrations | Pivot `vendor_tag`: `vendor_id` fk cascade, `vendor_tag_id` fk cascade, PK on both, `created_at`. |
| `2026_10_14_000410_add_issuer_visibility_and_qa_to_competitions_table.php` | Competitions (04xx) | `issuer_live_visibility` str(20) default `'blind_until_close'` (enum `IssuerLiveVisibility`: `blind_until_close`, `live`); `qa_closes_at` tstz6 null. **Data:** (1) every existing row → `blind_until_close` (the column default; the client wants it on the running demo); (2) `UPDATE competitions SET invitation_cutoff_at = effective_close_at WHERE status IN ('scheduled','live')`; (3) `UPDATE competitions SET min_participants = 2 WHERE status = 'draft' AND min_participants < 2`. |
| `2026_10_14_000411_add_visibility_to_comments_table.php` | Competitions | `comments.visibility` str(10) default `'public'` (enum `CommentVisibility`: `public`, `private`; existing rows stay public because everyone already saw them); `comments.answered_at` tstz6 null (top-level questions only). Index on `(competition_id, visibility, created_at)`. |
| `2026_10_14_000510_add_improved_best_to_offers_table.php` | Bidding (05xx) | `offers.improved_best` bool default false. It is set at insert from `OfferAcceptedContext::leadingAmountChanged`. It is **not** part of the ledger hash (same rule as the other non-hashed columns). Existing rows stay false; no backfill. |
| `2026_10_14_000610_add_is_contact_only_to_plans_table.php` | Billing (06xx) | `plans.is_contact_only` bool default false. |
| `2026_10_14_000611_create_enterprise_leads_table.php` | Billing | `enterprise_leads` (§11.2). |

Models, casts, factories and `@property` docblocks are updated with the columns:

- `CompetitionFactory` defaults `issuer_live_visibility = 'live'`, so the existing engine tests keep their assertions.
- The API default for **new** competitions (create and presets) is `blind_until_close`.
- Tests that create competitions through `POST /competitions` and then assert issuer amounts during live must send `rules.issuer_live_visibility = "live"`. The scope is `full` in tests, so this is allowed. Where a test asserts the blind behaviour, it stays blind.

---

## 5. Visibility model (items 9, 11, Q0)

### 5.1 Columns and their UI names

| Concept (UI) | API key (RulesInput / Rules) | Column | Values | Default (new drafts) | Who edits |
|---|---|---|---|---|---|
| What participants see: rank | `rules.rank_visibility` | `rank_visibility` | `full` («ترتيبهم الكامل»), `leading_flag` («هل هم المتصدرون فقط»), `none` («لا شيء») | from the preset (standard: `leading_flag`) | issuer, draft (core) |
| Show competitors' prices | `rules.show_prices` | `show_prices` | bool | `false` | issuer, draft (core) |
| What the issuer sees during live | `rules.issuer_live_visibility` | `issuer_live_visibility` | `blind_until_close`, `live` | `blind_until_close` | `live` only with `advanced_rules` (core → 422 `errors.feature_disabled_field` on `rules.issuer_live_visibility`) |

Presets do **not** carry `issuer_live_visibility`. A preset choice never changes it.

New validation rule (ARCHITECTURE §7.2):

| # | Rule | When | Field |
|---|---|---|---|
| R22 | `show_prices = true` ⇒ `rank_visibility ∈ {leading_flag, full}` | save | `rules.show_prices` (message `competitions.validation.prices_need_rank`: «لإظهار الأسعار اختر إظهار الترتيب أو التصدر.» / "To show prices, choose to show the rank or the leading status.") |
| R13 (amended) | `min_participants` in **2–50** | save | `rules.min_participants` |

R3 (`must_beat = best ⇒ show_prices`) is unchanged. When the web or mobile client turns prices off while `must_beat = best`, it also sets `must_beat = own`, with the inline note «عُدّل شرط التحسين إلى «تحسين العرض الذاتي» لأن الأسعار مخفية.» / "The improvement rule changed to "beat your own offer" because prices are hidden."

### 5.2 The issuer-blind rule (VisibilityProjector)

```php
// App\Modules\Bidding\Services\VisibilityProjector
public function issuerView(Competition $c): IssuerView      // enum: Full | SealedUntilClose | BlindUntilClose
{
    if ($c->format === Format::Sealed && $c->offers_opened_at === null) return IssuerView::SealedUntilClose; // unchanged rule
    if ($c->issuer_live_visibility === IssuerLiveVisibility::BlindUntilClose && $c->closed_at === null) return IssuerView::BlindUntilClose;
    return IssuerView::Full;
}
public function amountsHiddenFromIssuer(Competition $c): bool { return $this->issuerView($c) !== IssuerView::Full; }
public function identitiesHiddenFromIssuer(Competition $c): bool { return $this->issuerView($c) === IssuerView::BlindUntilClose; }
```

- `closed_at` is stamped by T5 and kept afterwards (BAFO round, award, not awarded). A cancel from `scheduled` or `live` never sets it (D-R1-03).
- Every issuer-facing projection reads these two methods. **Nothing else may decide issuer visibility.**

What the issuer (app API, public API, webhooks and exports alike) receives while `BlindUntilClose`:

| Surface | While blind | After reveal (`Full`) |
|---|---|---|
| `IssuerLiveSnapshot.issuer_view` (**new**) | `"blind_until_close"` | `"full"` (`"sealed_until_close"` for sealed before unlock) |
| `.leader` | `null` | as today |
| `.reserve_met` | `null` | as today |
| `.ranking` | `[]` (**empty**: no names, aliases or per-row activity) | as today |
| `.metrics.offers_count`, `participants_joined`, `participants_with_offers`, `invitations_count` | shown | shown |
| `.metrics.improvement_vs_start_bps` | `null` (it would reveal the leading amount) | as today |
| `.metrics.best_improvements_count` (**new**) | shown (count of offers with `improved_best`) | shown |
| `.activity` (**new**, both views) | the last 20 accepted, non-voided offers, newest first: `[{"seq": 57, "accepted_at": "…", "improved_best": true}]` | same |
| `.online_participants_count` | shown | shown |
| `.last_change.signal` (**new**, §6) | `best_improved` / `offer_no_improvement` / null | same |
| Competition (issuer projection) `.leading_amount_minor` | `null` | as today |
| Competition (issuer projection) `.issuer_view` (**new**) | as in the snapshot (also present in draft and scheduled) | – |
| `CompetitionListItem` (issuer) `.leading_amount_minor` | `null` | as today |
| `GET …/offers` (`[ParticipantStandingRow]`) | 200, `data: []`, `meta.issuer_view = "blind_until_close"` | as today, plus `meta.issuer_view = "full"` |
| `GET …/offers/log` (`OfferLogEntry`) | `participant: null`, `amount_minor: null`, `improved_best` shown | full entry plus `improved_best` |
| Realtime `offer.accepted` (issuer channel) | same anonymised `OfferLogEntry` | full entry plus `improved_best` |
| Realtime `live.updated` (issuer channel) | the blind snapshot above | full snapshot |
| Public API standings and offer log (`full` scope) | the same nulls; vendor refs omitted | as today |
| Webhooks `offer.submitted` / `offer.updated` (`full` scope) | `amount_minor: null`, `participant: null` | as today |
| `POST /integrations/exports` `type = results \| offer_log` (`full` scope) | 409 **`results_hidden_until_close`** | as today |
| `GET …/report`, `GET …/report/data`, award endpoints | unchanged rule: only after the first close (409 `report_not_available` / `invalid_state_transition`) | – |
| Notifications `offer.received`, `invitation.joined` | unchanged (no amounts; joining is not bidding) | – |
| `/admin` | everything (platform operator; never relayed to the issuer: support policy line in `docs/build/DEMO.md`) | – |

**Rules summary** (`RulesSummary`, `lang/*/competitions.php` `rules_summary.*`). New lines:

| Key | Variant | AR | EN |
|---|---|---|---|
| `issuer_blind` | issuer, when blind | لن تطّلع على الأسعار أو الترتيب أو هويات أصحاب العروض قبل الإغلاق، وستظهر لك مؤشرات النشاط فقط. | You will not see prices, rankings or bidder identities before closing; you will see activity signals only. |
| `issuer_blind_participant` | participant and invitee, when blind | لا يطّلع طارح المنافسة على الأسعار أو الترتيب قبل الإغلاق. | The issuer does not see prices or rankings before closing. |
| `timing_changes` | every viewer, always, **last line** (item 2) | قد تطرأ تعديلات في وقت المنافسة، لذا نأمل متابعة الإشعارات. | Changes to the competition timing may occur, so please follow your notifications. |

Participant projection: `rules.issuer_live_visibility` is included (it is not secret). Nothing else changes for participants.

### 5.3 "What participants see" (items 11 and Q0)

Server: no new columns (5.1). R22 applies. The tier presets keep their values (§13.5 changes only `min_participants`).

Web (B), StepRules (`components/competitions/wizard/StepRules.vue`):

- A new always-visible card **«ما يراه المتنافسون أثناء المنافسة» / "What participants see during the competition"** sits under the tier cards. It is no longer inside «إعدادات متقدمة».
- Three radio cards (`ChoiceCards`):
  - `full`: «ترتيبهم الكامل» / "Their full rank". Hint: «يرى كل متنافس ترتيبه بين المتنافسين، مثل: الثاني من خمسة.» / "Each participant sees their rank, e.g. 2nd of 5."
  - `leading_flag`: «هل هم المتصدرون فقط» / "Only whether they are leading". Hint: «يعرف كل متنافس إن كان عرضه هو المتصدر دون ترتيب.» / "Each participant only knows whether their offer is leading."
  - `none`: «لا شيء» / "Nothing". Hint: «يرى كل متنافس عرضه فقط.» / "Each participant sees only their own offer."
- A `UiSwitch` **«إظهار أسعار المتنافسين» / "Show competitors' prices"**. Hint: «يرى المتنافسون سعر العرض المتصدر، ومع الترتيب الكامل يرون قائمة الأسعار بأرقام مستعارة دون أسماء.» / "Participants see the leading price; with full rank they also see the price list under alias numbers, without names."
- While `none` is selected, the switch is disabled with the visible reason (FQ7) «اختر إظهار الترتيب أو التصدر أولاً لعرض الأسعار.» / "Choose to show the rank or the leading status first to show prices."
- A read-only info row: «ما تراه أنت: لا تظهر لك الأسعار ولا الترتيب قبل الإغلاق.» / "What you see: prices and rankings stay hidden from you until closing." In `full` with `advanced_rules`, it is a select instead: «مخفية حتى الإغلاق (موصى به)» / «مباشرة أثناء المنافسة».
- Editing any of these marks the tier card «مخصّص» (existing behaviour). `RulesAside` shows the server `rules_summary`.

Mobile (C):

- M36 (prices and schedule) gains the same three radios plus the switch (`BafoRadioGroup`, `BafoSwitch`), with the same disabling rule. The tier choice on M34 pre-fills them.
- The string "advanced settings are on the web" stays for the other rules only.

### 5.4 Issuer live UI while blind

Web (B):

- `components/competitions/issuer/LiveConsole.vue` renders a **blind panel** when `live.issuer_view === 'blind_until_close'`:
  - Title «العروض مخفية حتى الإغلاق» / "Offers are hidden until closing".
  - Body: «حفاظاً على عدالة المنافسة لا تظهر لك الأسعار ولا الترتيب ولا هوية أصحاب العروض قبل الإغلاق. تظهر لك هنا مؤشرات النشاط، وتُكشف النتائج كاملة عند الإغلاق.» / "To keep the competition fair, prices, rankings and bidder identities stay hidden until closing. You see activity signals here; full results are revealed at closing."
  - Five counters: «العروض المستلمة» offers_count, «متنافسون قدّموا عروضاً» participants_with_offers, «المنضمّون» participants_joined, «متصلون الآن» online, «مرات تحسّن أفضل عرض» best_improvements_count.
  - An activity feed from `activity` plus `offer.accepted`. Each row is time plus «تحسّن أفضل عرض» (green chevron) or «عرض جديد لم يحسّن أفضل عرض» (neutral dot).
  - Countdown.
- `RankingTable`, `OfferFeed` and the leader card are not rendered while blind.
- The W20 Offers tab shows the same lock empty state. The W22 Award tab is unchanged (closed only).

Mobile (C): M46 Live monitor and the M38 leading-offer row show the same panel and copy. The leading-offer row reads «مخفي حتى الإغلاق» / "Hidden until closing".

---

## 6. Live signals: sounds, vibration, in-room toasts (items 8 and 9)

### 6.1 Server payload

`App\Modules\Bidding\Data\OfferAcceptedContext` gains:

- `int $bidderParticipantId`;
- `?int $leaderParticipantIdAfter`;
- `?int $leaderParticipantIdBefore` (it replaces the use of `previousLeaderParticipantId`, which is kept as an alias).

`leadingAmountChanged` already exists and is the issuer's "best improved".

`LastChange` gains the internal fields `?OfferAcceptedContext $offerContext` and `?OfferStage $stage`. It renders per audience:

```php
public function toIssuerArray(): array                    // {kind, reason, signal}
public function toParticipantArray(int $participantId, Competition $c): array   // {kind, reason, signal}
```

**Participant `last_change.signal`**: computed per recipient. It is non-null only when all of these hold:

- `kind = offer`;
- `stage = live`;
- `rank_visibility ∈ {leading_flag, full}`.

| Recipient | Condition | `signal` |
|---|---|---|
| the bidder | leader after, not leader before | `became_leader` |
| the bidder | leader before and after | `kept_lead` |
| the bidder | not leader after | `offer_not_leading` |
| another participant | leader before, not leader after | `lost_lead` |
| anyone else | – | `null` |

**Issuer `last_change.signal`**: non-null only for `kind = offer` and stage `live` or `initial`. It is null for sealed and BAFO, where nothing is comparable.

| Condition | `signal` |
|---|---|
| `leadingAmountChanged` (the first offer counts) | `best_improved` |
| otherwise | `offer_no_improvement` |

Delivery rules:

- **Realtime `live.updated`** (both channels) carries the signal for the recipient. The recipient sets of §7.10 are unchanged. They already include the bidder and the previous and new leaders for `leading_flag` and `full`.
- **`POST …/offers` 201**: `data.live.last_change` describes the caller's own offer, with the bidder signal. An idempotent replay (200) returns `kind = snapshot` and `signal = null`.
- **`GET …/live`** (resync) always returns `{kind: "snapshot", reason: null, signal: null}`.
- **`offer.accepted`** (issuer channel) carries `improved_best` but **is not used for sounds**: one sound source only (`live.updated`).

Shapes (API.md §2.8 amended):

```json
"last_change": {"kind": "offer", "reason": null, "signal": "became_leader"}
```

The values of `signal` are `became_leader`, `kept_lead`, `lost_lead`, `offer_not_leading`, `best_improved`, `offer_no_improvement` and `null`. Clients ignore unknown values.

### 6.2 Client behaviour (web and mobile identical)

| `signal` | Who | Sound | Haptic (mobile) | Toast (in the live room) AR / EN | Tone |
|---|---|---|---|---|---|
| `became_leader` | participant | `positive` | `HapticFeedback.mediumImpact()` | «عرضك الآن العرض المتصدر» / "Your offer is now the leading offer" | success |
| `kept_lead` | participant | `positive` | `lightImpact()` | «استُلم عرضك وما زال متصدراً» / "Offer received. You are still leading" | success |
| `lost_lead` | participant | `negative` | `heavyImpact()` twice, 150 ms apart | «تجاوزك متنافس آخر، ولم يعد عرضك متصدراً» / "Another participant took the lead from you" | warning (amber, never red: S2) |
| `offer_not_leading` | participant | `negative_soft` | `heavyImpact()` | «استُلم عرضك، لكنه ليس العرض المتصدر» / "Offer received, but it is not the leading offer" | warning |
| `best_improved` | issuer | `positive` | `mediumImpact()` | «تحسّن أفضل عرض» / "The best offer improved" | success |
| `offer_no_improvement` | issuer | `negative_soft` | `lightImpact()` | «وصل عرض جديد لم يحسّن أفضل عرض» / "A new offer arrived without improving the best offer" | neutral |

Rules:

- **Trigger.** A sound plays only when the client **applies** a snapshot (`v > lastAppliedV`) whose `last_change.signal` is non-null. Each snapshot plays at most one sound.
- **Debounce.** Within 1.5 s, keep the highest-priority signal only. The order is `lost_lead > became_leader > offer_not_leading > kept_lead`, and for the issuer `best_improved > offer_no_improvement`.
- **Where.** Only on the live room or console screen. On web, a hidden tab still plays. On mobile, nothing plays while the app is in the background; the existing `standing.lost_lead` push covers that case.
- **Mute.** One switch, «الأصوات والاهتزاز» / "Sounds and vibration", sits in the room header (speaker icon, 44 px target). It is stored per device: web `localStorage['bafo_live_feedback']` (`on`/`off`, every read and write wrapped in try/catch, default `on`); mobile `PreferenceKeys.liveFeedback = 'bafo.live_feedback'`, added to `PreferenceKeys.all`. On iOS the mute switch is respected (`AudioContextConfig(respectSilence: true)`).
- **Autoplay (web).** The `AudioContext` is created and resumed on the first user gesture inside the room (pointerdown or keydown). Until then, toasts show without sound. The files are preloaded with `fetch` and `decodeAudioData`.
- **Screen readers.** The toast text goes through the existing throttled live region (`useThrottledAnnouncer`).

### 6.3 Sound assets (license-free, generated)

`scripts/generate-live-sounds.mjs` (owner B) is plain Node with no dependencies and deterministic output. It writes the same three files to `apps/web/public/sounds/` and `apps/mobile/assets/sounds/`, as 22 050 Hz mono 16-bit PCM WAV, each under 30 KB. The outputs are committed.

| File | Synthesis |
|---|---|
| `positive.wav` | Rising arpeggio C5 523.25 Hz → E5 659.25 → G5 783.99, each note 90 ms (10 ms attack, 60 ms release), then G5 sustained 200 ms with decay. Sine plus 20% 2nd harmonic. Peak −6 dBFS. |
| `negative.wav` | G4 392.00 Hz (180 ms), then D#4 311.13 Hz (320 ms) with a −30 cent downward glide. Triangle wave. Peak −8 dBFS. |
| `negative_soft.wav` | One 250 ms glide E4 329.63 → C4 261.63. Sine. Peak −12 dBFS. |

### 6.4 Implementation map

| Owner | Files |
|---|---|
| A | `Bidding/Data/{OfferAcceptedContext,LastChange}.php`; `Bidding/Actions/SubmitOffer.php` (fill the context fields; set `offers.improved_best`); `Bidding/Services/{LiveBroadcaster,VisibilityProjector}.php` (per-recipient `last_change`, `issuer_view`, `activity`, blind rules); `Bidding/Http/Controllers/AppV1/OfferController.php` (response `last_change`); `Bidding/Broadcasting/{IssuerLiveUpdated,ParticipantLiveUpdated,OfferAcceptedBroadcast}.php` |
| B | `composables/useLiveSignals.ts` (new: preload, unlock, debounce, mute, play); `composables/useLiveReducer.ts` (emit `signal` on apply); `components/live/ParticipantRoom.vue`, `components/competitions/issuer/LiveConsole.vue` (toast, mute switch); `types/api/bidding.ts` (`LiveSignal`, `IssuerView`, `activity`) |
| C | `lib/core/feedback/live_feedback_service.dart` (new: interface; an `audioplayers` implementation plus `HapticFeedback`; a no-op fake for tests); `features/live/presentation/live_room_bloc.dart` (emit signal on apply); `live_room_screen.dart` (toast, mute action); `features/issuer/presentation/live/*` (M46); `pubspec.yaml`: `audioplayers` (latest stable 6.x that resolves; pin through the lock file) and `assets/sounds/` |

---

## 7. Invitations (items 1, 5, 17b)

### 7.1 Visible before subscribing (item 1)

**Diagnosis.** On the server, the `plan_required` access state already exists, and the participating list already includes such invitations (`GET /competitions?role=participant`). The local DB has no unbound invitations whose e-mail belongs to a verified user. The hosted symptom has three plausible causes, and **all three are fixed**:

1. `AttachPendingInvitations` is a **queued** listener. On the free host, the worker shares the API container, so binding could lag or be lost.
2. No invitation e-mail was sent (MAIL_MAILER=log), so the supplier never saw the invitation link.
3. Nothing on Home tells a plan-less organisation that invitations are waiting.

| Change | Owner | Detail |
|---|---|---|
| Synchronous binding | A | `Competitions\Listeners\AttachPendingInvitations` stops queueing: it implements `ShouldHandleEventsAfterCommit` only. A second trigger runs the same update on the **new** event `Identity\Events\UserLoggedIn(User $user)`. It is a plain event (ARCHITECTURE §10) that `Identity\Actions\SignIn` dispatches after a successful sign-in; it does not exist today. The query is unchanged (sent or viewed, `organization_id` null, e-mail equals the user's, not the user's own competitions). |
| `access.cta` | A | `ParticipationAccess` gains `cta: "start_trial" \| "subscribe" \| null`. When `state = plan_required`, it is `start_trial` if `organization.trial_available`, otherwise `subscribe`. In every other state it is `null`. It is present everywhere `access` is (competition invitee and participant projections, list items). |
| Home alert | A | New `alerts[].code = invitations_waiting_plan`, `params: {"count": n}`, added when the organisation has n ≥ 1 sent or viewed invitations to `scheduled`/`live` competitions and no current subscription. It comes **first** in `alerts`. |
| Guest lookup | A | `POST /invitations/lookup` gains `requires_subscription: bool`: false when a sponsored pass is reserved for the invitation, true otherwise. A guest never learns the organisation's plan. |
| In-app and push | A | `competition.invited` params gain `requires_plan: bool`, computed at send time. When true, the suffix `notifications.competition_invited.body_plan_suffix` is appended: « يتطلب الانضمام اشتراكاً فعّالاً.» / " Joining requires an active subscription." |
| Invitation e-mail | A | Variant `non_subscriber` (§12.4). |
| Web (B) | B | **`AccessStateCard.vue`** (`plan_required`): title «الانضمام يتطلب اشتراكاً فعّالاً» / "Joining requires an active subscription". Body: «دعتكم {issuer} إلى هذه المنافسة. لقبول الدعوة والدخول في المنافسة تحتاج منشأتكم إلى اشتراك فعّال في بافو. ابدؤوا الفترة التجريبية المجانية أو اشتركوا، ثم انضموا قبل إغلاق المنافسة.» / "{issuer} invited you to this competition. To accept the invitation and enter the competition, your company needs an active BAFO subscription. Start the free trial or subscribe, then join before the competition closes." Primary button by `access.cta`: `start_trial` → «ابدأ الفترة التجريبية المجانية» (`POST /billing/trial`, then refetch the competition, then `JoinDialog` opens automatically when the state is `join_required`); `subscribe` → «اشترك الآن» → W31 `?return=/dashboard/competitions/{id}`. Secondary: Decline. Without `billing.purchase`: text «اطلبوا من مالك حساب المنشأة الاشتراك.» / "Ask your company's account owner to subscribe." **`CompetitionCard.vue`** (W23): the same CTA inline. **Home** (`components/home/AlertBanners.vue`): `invitations_waiting_plan` → «لديكم {count} دعوة بانتظار الاشتراك» (AR plural forms; EN "You have {count} invitation(s) waiting for a subscription") with the CTA by trial availability. **W03** `/invitations` (guest): when `requires_subscription`, the line «لقبول هذه الدعوة تحتاج منشأتك إلى اشتراك فعّال في بافو، ويمكنك بدء فترة تجريبية مجانية بعد إنشاء الحساب.» / "To accept this invitation your company needs an active BAFO subscription. You can start a free trial after creating your account." |
| Mobile (C) | C | Participating card and M17 invitee view (`participant_competition_card.dart`, `participant_competition_screen.dart`): `plan_required` shows an info card «يتطلب قبول الدعوة اشتراكاً فعّالاً. ابدأ الفترة التجريبية أو اشترك من لوحة تحكم بافو على الويب، ثم انضم من هنا.» / "Accepting the invitation requires an active subscription. Start the free trial or subscribe from the BAFO web dashboard, then join here." There is **no link or button** (SCREENS §3.2 entitlement-only rule). Pull-to-refresh refetches. The Home alert is shown with the same text. |

### 7.2 Join any time until close (item 5)

| Rule | Value |
|---|---|
| Cutoff at publish | `invitation_cutoff_at = scheduled_close_at − competitions.invite_cutoff_minutes` (the setting **default becomes 0**), never earlier than `opens`. The final window no longer sets the cutoff (D-R1-05). |
| Cutoff on extension | `CompetitionTiming::extend()` (the only implementation of `CompetitionTimingService`) sets `invitation_cutoff_at = new effective_close_at − invite_cutoff_minutes` for **every** kind (auto, manual, admin). `ExtendCompetition` drops its own cutoff shift. |
| Join guard | Unchanged in code (`now < invitation_cutoff_at`, competition `scheduled`/`live`). With the setting at 0, it means "until close". |
| Invite guard | Unchanged in code (`now < invitation_cutoff_at`). The issuer can invite until close. |
| Expiry | The tick (5) and the close (T5) expire sent and viewed invitations, as today. |
| Late joiner | Gets the full live view immediately. Bidding uses the normal rules. Auto-extend (when on) protects against sniping. |
| Copy | The join-deadline label becomes «يمكنك الانضمام حتى إغلاق المنافسة» / "You can join until the competition closes" when `join_deadline == effective_close_at` (web `invitations.join_deadline_until_close`, ARB `invitationsJoinUntilClose`). Otherwise the existing deadline label stays. |
| Existing data | The migration (§4) backfills scheduled and live rows. |

### 7.3 «بريد إلكتروني» label (item 17b)

| Key | Old AR | New AR | New EN |
|---|---|---|---|
| web `invitations.picker.tabs.email` | بالبريد | **بريد إلكتروني** | E-mail |
| web `invitations.picker.add_emails` | إضافة العناوين \| … | إضافة البريد الإلكتروني \| إضافة بريد إلكتروني واحد \| إضافة بريدين إلكترونيين \| إضافة {count} عناوين بريد إلكتروني \| إضافة {count} عنوان بريد إلكتروني \| إضافة {count} عنوان بريد إلكتروني | Add e-mail \| Add {count} e-mails (existing EN plural style) |
| web `invitations.picker.emails_hint` | …وافصل بين العناوين… | الصق قائمة رسائل البريد الإلكتروني وافصل بينها بفاصلة أو مسافة أو سطر جديد. مثال: a@co.sa, b@co.sa | unchanged |
| ARB `issuerInviteTabEmail` | بالبريد | **بريد إلكتروني** | E-mail |
| ARB `issuerInviteEmailsHelper` | افصل بين العناوين… | افصل بين رسائل البريد الإلكتروني بفاصلة أو مسافة أو سطر جديد. | unchanged |

B and C also search their locale files for any remaining «تعديل العناوين» or «العناوين» in invite contexts and apply the same wording. «عناوين المنافسات» (titles) stays.

---

## 8. Editing after publish and extension (items 2 and 4)

### 8.1 Edit

| Status | Editable (PATCH `/competitions/{id}`) | Attachments |
|---|---|---|
| draft | everything (wizard) | add, edit, remove |
| scheduled | `title`, `description`, `category_id`, `category_other_text`, `region_id`, `bidding_opens_at`, `scheduled_close_at` (unchanged) | add, edit, remove |
| live | `title`, `description` (unchanged) | add (addendum), edit title; remove → 409 `competition_not_editable` (unchanged) |
| closed and later | nothing | nothing |

Changes:

- **Notifications.** `competition.updated` and `competition.extended` recipients **add the users of invitee organisations** whose invitation is sent or viewed (known organisations).
- **Schedule changes** (`fields ∋ schedule`) bypass the 10-minute throttle of `competition.updated`.
- **E-mail.** Manual and admin `competition.extended`, and `competition.updated` with `schedule` while scheduled, are **also e-mailed** to participant and invitee users. This uses the notification mail channel with the shared theme and no amounts.
- **Web (B).** The detail header `ActionBar.vue` shows **«تعديل المنافسة» / "Edit competition"** as a primary-outline button (not in an overflow menu) whenever `permissions.can_edit` and the status is scheduled or live. `EditForm.vue`:
  - adds a «المستندات» section with `AttachmentManager` (add in scheduled and live, remove only in scheduled);
  - adds an «تمديد الإغلاق» button that opens `ExtendDialog`;
  - adds a fixed note «القواعد (الأسعار والتحسين وما يراه المتنافسون) مقفلة بعد النشر حفاظاً على عدالة المنافسة. سيُبلَّغ المتنافسون والمدعوون بأي تعديل.» / "Rules (prices, improvement and what participants see) are locked after publishing to keep the competition fair. Participants and invitees are notified of any change."
- **Mobile (C).** The issuer edit screen (`features/issuer/presentation/edit/`) gets the same note. Uploading documents stays web-only in core (`MobileSurface.documentUpload`).
- **Join dialog (B, C).** `JoinDialog.vue` and the mobile join sheet show the `timing_changes` sentence as a highlighted line above the terms checkbox, in addition to the rules summary (§5.2).

### 8.2 Extend in core (item 4)

`POST /competitions/{competition}/extend` · issuer, `competitions.manage` · route middleware `feature:extend_competition` (now true in core).

| Guard | Rule | Error |
|---|---|---|
| Status | `scheduled` **or** `live` (was live only) | 409 `invalid_state_transition` |
| New close | `new_close_at ≥ effective_close_at + competitions.min_extend_minutes (5)` and `new_close_at − coalesce(bidding_opens_at, now) ≤ max_duration_days` | 422 `extend_invalid` (`details.min_new_close_at`) |
| Reason | required, 5–1000 | 422 `validation_failed` |

Effect:

- `CompetitionTiming::extend(kind manual)` runs.
- While **scheduled**, it also sets `scheduled_close_at = new_close_at`.
- `hard_stop_at += delta` when set. The cutoff follows (§7.2). The close job is re-dispatched.
- `CompetitionExtended` fires, and with it the notifications (in-app, push and mail, §8.1).
- The rest of ARCHITECTURE §7.17 applies unchanged.

Web (B), `ExtendDialog.vue`:

- Quick picks «+30 دقيقة», «+ساعة», «+يوم», «مخصص» (Riyadh picker). Each is computed from `effective_close_at`, and the client checks the minimum against `min_new_close_at`.
- Reason chips «طلب المتنافسين وقتاً إضافياً» / "Participants asked for more time", «تحديث المستندات» / "Documents updated", «أخرى» / "Other". "Other" requires text. Each chip fills the reason text.
- The flag check `features.enabled('extend_competition')` stays, but the condition becomes `status in [scheduled, live]`.

Mobile (C):

- New **M63 Extend sheet** (`features/issuer/presentation/detail/extend_sheet.dart`): the same quick picks, a Riyadh date-time picker for custom, and the reason chips plus text.
- Shown from the M38 action sheet when `permissions.can_extend` and `flags.extend_competition`.
- The old "extend on the web" row stays code-only (gated off).

Ops panel: the Extend action on the competition view is visible in core (§16).

---

## 9. Q&A room (item 12)

### 9.1 Rules

| Aspect | Rule |
|---|---|
| Opens | At publish (scheduled or live). That is when invitations are sent. Draft: no Q&A. |
| Closes | `qa_effective_closes_at = qa_closes_at ?? effective_close_at` (it follows extensions while null). Posting is allowed while status ∈ {scheduled, live, closed, bafo_round} **and** now < `qa_effective_closes_at`. Otherwise 409 `comments_closed` with `details.closes_at`. Reading is allowed in any status after publish. |
| Who sets the closing date | Users with `competitions.manage_all` (owner and admin; in core the owner). This is the "company admin/owner" of item 12. |
| Who can read | The issuer (all members). Joined participants. **Invitees** with status sent or viewed (it covers plan_required too). Declined, revoked and expired invitees cannot read. |
| Who can ask | Participants and invitees (sent or viewed) with an active account (the account gate). They can post a top-level question, or reply under **their own organisation's** questions. |
| Who can answer | Any issuer member: replies to any question, or posts top-level announcements. |
| Visibility | A question is created **`private`**: visible to the issuer and the asker's organisation. The issuer's reply carries `visibility`: `public` (the default in the UI; the whole thread becomes public) or `private` (the thread stays private). The issuer may switch a thread later with `PATCH`. Announcements are always `public`. Replies inherit the thread's visibility. |
| `answered_at` | Set on the first issuer reply to a question. |
| Anonymity | See the author projection below. Aliases are **not** shown to others. Invitees have no alias. |
| Limits | `body` 1–2000. Throttle `qa`: 10 posts per hour per user per competition (429 `too_many_requests`). |

**Author projection** (it replaces API.md §2.7):

| Author | Issuer sees | Author's own organisation sees | Others see |
|---|---|---|---|
| issuer | `{"kind": "issuer", "organization_name"}` | same | same |
| participant | `{"kind": "participant", "alias_no", "organization_name"}` | `{"kind": "me"}` | `{"kind": "participant"}` (no alias, no name), shown as «أحد المتنافسين» / "A participant" |
| invitee (not joined) | `{"kind": "invitee", "organization_name"}` | `{"kind": "me"}` | `{"kind": "participant"}` |

The invitee case is decided at read time. The author is an invitee when the author's organisation has no participant row and `is_issuer` is false.

### 9.2 API

**`GET /competitions/{competition}/comments`** · issuer / participant / invitee (sent, viewed)

- Returns the visible threads (`[Comment]`, newest first, replies oldest first, paginated by top-level comment).
- `meta.qa = {"closes_at", "effective_closes_at", "open": bool, "can_post": bool, "unanswered_count": int (issuer only)}`.
- Query `filter = unanswered | all` (issuer only, default `all`).

**`POST /competitions/{competition}/comments`** · issuer member / participant / invitee

| Field | Rules |
|---|---|
| `body` | required, 1–2000 |
| `parent_id` | nullable. For participants and invitees: a top-level question of their own organisation. For the issuer: any top-level comment. |
| `visibility` | issuer **replies** only: in:public,private, default `public`. Prohibited for participants and invitees (422 `validation_failed` on `visibility`). Ignored on issuer top-level posts, which are always public. |

Response 201 `Comment`. Errors: `comments_closed` (409), `forbidden` (403), `too_many_requests` (429).

**`PATCH /competitions/{competition}/comments/{comment}`** · issuer, `competitions.manage`

- Body `{visibility}`, for a top-level participant or invitee question only. It returns the `Comment`.
- Audited as `comment.visibility_changed`.

**`PUT /competitions/{competition}/qa`** · perm `competitions.manage_all`

- Body `{closes_at: datetime | null}`. Allowed in draft, scheduled, live, closed and bafo_round.
- `closes_at` must be greater than now and at most `effective_close_at + setting competitions.qa_max_days_after_close (14) days`. In draft it is checked against `scheduled_close_at`.
- Response `{"closes_at", "effective_closes_at", "open"}`.
- Errors: 403 `forbidden`; 422 **`qa_closes_at_invalid`** (`details.max`); 409 `competition_not_editable` (terminal statuses).

**Comment resource** (API.md §2.7 amended):

```json
{"id": "01j…", "parent_id": null, "body": "هل يشمل السعر التوصيل؟", "visibility": "private",
 "answered_at": null, "author": {"kind": "me"}, "created_at": "…", "replies": []}
```

**Competition projections:**

- Issuer, participant and invitee projections gain `qa: {"closes_at", "effective_closes_at", "open"}`.
- `permissions.can_comment` follows §9.1.
- The issuer gains `permissions.can_manage_qa` (= `competitions.manage_all`) and `counts.unanswered_questions`.

**Realtime:**

- `comment.created` goes to the issuer channel always. On participant channels:
  - public → all;
  - private → only the asker's channel, if the asker is a participant.
- New event `qa.changed` `{competition_id, comment_id, server_time}` (no body) goes to the issuer channel and **all** participant channels after a visibility change. Clients refetch `GET …/comments`.
- Invitees have no competition channel. They get `notification.created` on `user.{id}` and refetch when the Q&A screen is open.

**Notifications** (`comment.created`, recipients amended; `params.kind` ∈ `question`, `answer`, `announcement`):

| Event | Recipients | Body key (AR / EN) |
|---|---|---|
| Question (participant or invitee) | issuer team | `comment_created.body_question`: «وصل سؤال جديد في «:competition_title».» / "A new question arrived in “:competition_title”." |
| Public answer, or a thread made public | all participant users and invitee users (sent or viewed) | `body_answer_public`: «نُشرت إجابة جديدة في أسئلة «:competition_title».» / "A new answer was published in the Q&A of “:competition_title”." |
| Private answer | the asker organisation's users | `body_answer_private`: «أجاب طارح المنافسة عن سؤالك في «:competition_title».» / "The issuer answered your question in “:competition_title”." |
| Announcement | all participant users and invitee users | `body_announcement`: «إعلان جديد من طارح المنافسة في «:competition_title».» / "New announcement from the issuer in “:competition_title”." |

The existing push throttle (1 per 5 minutes per competition per user) is kept.

### 9.3 Clients

Web (B):

- **Issuer W18 `QaBoard.vue`.** Filter «بلا إجابة / الكل» with a badge count. Each thread shows a visibility chip: «خاص» (neutral, lock icon) or «منشور للجميع» (info). The reply composer has a segmented control «إجابة للجميع (يُنشر السؤال دون اسم السائل)» / "Answer everyone (the question is published without the asker's name)" versus «إجابة خاصة للسائل» / "Private answer to the asker". There is a «نشر للجميع» / "Publish to everyone" action on private threads, and an announcement composer.
- **Settings card** (only when `can_manage_qa`): «تبقى غرفة الأسئلة مفتوحة حتى: [إغلاق المنافسة (افتراضي)] / [تاريخ محدد]», a Riyadh picker, and a save button that calls `PUT …/qa`. The same control appears in the wizard step 4 under the documents section, for drafts.
- **Participant `Qa.vue`, `QaItem.vue` and the invitee view (`InviteeView.vue` gains a «الأسئلة» tab).** Composer note: «يرى طارح المنافسة سؤالك. لا يظهر لغيرك إلا إذا نشر الطارح الإجابة للجميع، ودون اسم منشأتك.» / "The issuer sees your question. Others see it only if the issuer publishes the answer to everyone, and never with your company's name." Closed state: «أُغلقت غرفة الأسئلة في {date}.»
- Route W18 allows the invitee role.

Mobile (C):

- `features/qa/presentation/{qa_bloc,qa_screen}.dart` get the same features: invitee access from M17, visibility chips, the issuer reply visibility choice, the publish action, and a Q&A settings sheet (M64) for `can_manage_qa`.
- The route `/competitions/{id}/qa` accepts invitees.

---

## 10. Supplier book (items 10 & 23, 21)

### 10.1 Scope in core

`vendor_directory` = true. The W25 page is renamed **«دليل الموردين» / "Supplier book"**, with nav key `vendors`, permission `competitions.create` (unchanged).

| Field | Core form | `integrations_api` on |
|---|---|---|
| `name`* , `email`* , `phone`, `contact_name` | shown | shown |
| `categories` (platform categories, multi) | shown, as «التخصصات (من فئات المنصة)» | shown |
| `tags` (free, multi, created inline) | shown, as «وسوم خاصة بكم» | shown |
| `notes` | shown (issuer-private) | shown |
| `cr_number`, `region`, `city` | under the «تفاصيل إضافية» disclosure | shown |
| `name_en`, `vat_number`, `status = blocked`, `external_refs` | hidden (values kept) | shown |

### 10.2 API (Integrations)

All routes below carry `feature:vendor_directory` and use `VendorPolicy` (`competitions.create`).

| Method and path | Name | Request | Returns / errors |
|---|---|---|---|
| `GET /vendor-tags` | `app.v1.vendor-tags.index` | – | `[VendorTag]`, sorted by name, ≤ 200 |
| `POST /vendor-tags` | `app.v1.vendor-tags.store` | `name` (required, 1–60, unique per organisation case-insensitively → 422 on `name`) | 201 `VendorTag`; 422 **`vendor_tag_limit_reached`** (> 200 per organisation) |
| `PATCH /vendor-tags/{tag}` | `app.v1.vendor-tags.update` | `name` | `VendorTag` |
| `DELETE /vendor-tags/{tag}` | `app.v1.vendor-tags.destroy` | – | 204 (detaches from vendors) |
| `GET /vendors` | (existing) | adds `tag_id` (comma list, any-of) and `category_id` (comma list, any-of); `q` also searches `contact_name` and `phone` | Paginated `[Vendor]` |
| `POST/PATCH /vendors` | (existing) | adds `tag_ids[]` (the organisation's tags) and `new_tags[]` (names created on the fly, ≤ 10 per call); at most 20 tags per vendor → 422 `vendor_tag_limit_reached` | `Vendor` |
| `POST /competitions/{competition}/invitations/from-vendors` | `app.v1.competitions.invitations.from-vendors` (Competitions route, Integrations read) | `vendor_ids[]`, `tag_ids[]`, `category_ids[]` (at least one non-empty), `sponsored` (bool, only when `flags.sponsorship`) | 201 `[Invitation]`, with `meta: {"created": n, "skipped": [{"vendor_id", "email", "code"}]}` where `code` ∈ `invitation_duplicate`, `vendor_blocked`, `cannot_invite_own_organization`. Errors: 422 **`no_vendors_matched`** (the expansion is empty, or everything is skipped); `max_participants_exceeded` (nothing created); `invitation_cutoff_passed`; `sponsorship_payment_required` (409, `details.quote`); `invalid_state_transition`. |

- **Expansion.** The union of active vendors of the caller's organisation that match any given id, tag or category, ordered by name, at most 200.
- **Skipping.** Unlike `POST …/invitations`, duplicates and blocked vendors are **skipped** rather than rejecting the whole call. That is the "one click" behaviour.
- **Creation.** It goes through `InviteParticipants` with `vendor_id` rows (the e-mail resolution of §13.11).

```json
// VendorTag
{"id": "01j…", "name": "مقاولات كهربائية", "vendors_count": 12, "created_at": "…"}
// Vendor (API.md §2.12) gains
"tags": [{"id": "01j…", "name": "مقاولات كهربائية"}]
```

### 10.3 Clients

Web (B):

- **W25** (`pages/dashboard/vendors/`):
  - A left filter rail (stacked on mobile) with chips for tags and categories plus counts.
  - A table with name, contact, e-mail, phone, specialties and tags.
  - Add and edit drawer (§10.1 fields; tags through a combobox that creates on Enter).
  - A tag manager dialog (rename, delete).
  - Bulk select → «دعوة إلى منافسة…» (a picker of the issuer's draft, scheduled and live competitions → `from-vendors`).
  - The import button (§10.4).
- **InvitePicker** (W15 step 4, W17): the «دليل الموردين» tab is visible in core. It shows tag and category chips at the top, each with **«دعوة الكل ({n})» / "Invite all ({n})"**, which calls `from-vendors` with `tag_ids` or `category_ids`. A result toast reads «أُضيف {created}، وتم تجاوز {skipped}».

Mobile (C):

- The M40 «دليل الموردين» segment is visible (flag true), with tag and category filter chips and «دعوة الكل».
- There is no supplier-book management on mobile (web-only notice «يُدار دليل الموردين من لوحة التحكم على الويب.»).

### 10.4 Supplier import (item 21 path; flag `supplier_import`)

Routes use `feature:supplier_import` and `VendorPolicy::create`. They reuse the `ImportJob` machinery of ARCHITECTURE §14.7 with `type = vendors`.

| Method and path | Name |
|---|---|
| `GET /vendors/imports/template?format=csv\|xlsx` | `app.v1.vendors.imports.template` |
| `POST /vendors/imports` (multipart `file`, `mode = validate\|commit`) | `app.v1.vendors.imports.store` → 202 `ImportJob` |
| `GET /vendors/imports/{job}` | `app.v1.vendors.imports.show` |

The template columns in core are:

- `name`*, `email`*, `phone`, `contact_name`;
- `categories` (codes **or** localised names, `;`-separated);
- **`tags`** (`;`-separated, created when missing);
- `cr_number`, `city`, `notes`.

AR or EN headers are accepted. The full template (§14.7) stays at `/integrations/imports/templates/vendors` under `csv_import_export`.

KSA phone numbers in local form (`05XXXXXXXX`, `5XXXXXXXX`, `9665…`) are normalised to E.164 `+9665XXXXXXXX`. Upsert is by e-mail within the organisation.

Web: an import dialog on W25 reuses `useJobPoll`. It shows the validate step with the errors preview, then commit. Mobile: none.

---

## 11. Plans and enterprise (items 16, 17a)

### 11.1 Plan features (item 16)

`BillingReferenceSeeder` (it runs on every hosted boot) sets `features` on `single`, `plus` and `pro` to the **seat line**, followed by these six lines in this order:

| # | AR | EN |
|---|---|---|
| 1 | حوكمة وشفافية في جميع مراحل التفاوض | Full governance and transparency across negotiations |
| 2 | مزادات عكسية تقلل التكاليف وترفع الكفاءة | Reverse auctions that reduce costs and enhance efficiency |
| 3 | مزايدات تنافسية (تصاعدية) لبيع الأصول والفائض | Competitive (forward) auctions to sell assets and surplus |
| 4 | إدارة وتقييم الموردين بذكاء وسهولة | Smart supplier management and evaluation |
| 5 | تقارير فورية تدعم اتخاذ القرار | Real-time reports for informed decisions |
| 6 | تواصل مباشر مع جميع الموردين في آن واحد | Instantly communicate with all suppliers at once |

Web (B):

- The landing `components/landing/Plans.vue` and `components/billing/PlanCard.vue` render **all** feature lines, with a check icon and the green chevron as the bullet.
- The landing shows up to 3 priced plans plus the enterprise card.
- RELEASE_SCOPE §6.1 row 6 is amended: "all feature lines; enterprise card last".

### 11.2 Enterprise plan and RFQ leads (item 17a)

**Plan.** The seeder adds code `enterprise`:

- `is_contact_only = true`;
- prices, list prices and seats `null`;
- `is_custom = false`, `is_featured = false`, `sort_order = 90`.

| Field | AR | EN |
|---|---|---|
| `name` | الشركات الكبرى والجهات شبه الحكومية | Enterprise and semi-government |
| `description` | إعدادات وميزات مخصّصة، وتدريب لفريقكم، ودعم فني مخصّص. السعر حسب احتياجكم. | Custom settings and features, staff training and dedicated support. Priced to your needs. |
| `features` | إعدادات مخصّصة وميزات إضافية حسب احتياجكم • تدريب فريق المشتريات على المنصة • دعم فني مخصّص ومدير حساب • عدد المستخدمين حسب الحاجة • التكامل مع أنظمة تخطيط الموارد (ERP) • + the six lines of §11.1 | Custom settings and extra features for your needs • Training for your procurement team • Dedicated technical support and account manager • As many users as you need • ERP integration • + the six lines |

API changes:

- **`GET /plans`.** The enterprise plan is **always** included (both scopes), last. `Plan` gains `"is_contact_only": bool`.
- **Checkout.** Checking out a contact-only plan → 422 **`plan_contact_only`** (Billing).
- **Custom plan.** It stays behind `custom_plan_quote`.

**`enterprise_leads` table** (Billing):

| Column | Type | Null | Notes |
|---|---|---|---|
| id / public_id | | | ULID |
| company_name | str(200) | yes | |
| contact_name | str(150) | yes | |
| email | str(255) | | required |
| phone | str(20) | yes | E.164 KSA |
| procurement_staff_count | integer | yes | 0–100000 |
| users_count | integer | yes | 0–100000 |
| procurement_value_minor | bigint | yes | halalas, ≥ 0 |
| procurement_value_period | str(10) | yes | `annual`, `monthly`; required with the value |
| erp_system | str(30) | yes | `sap`, `oracle`, `microsoft_dynamics`, `odoo`, `other`, `none` |
| erp_other | str(100) | yes | required when `other` |
| active_suppliers_count | integer | yes | |
| approved_suppliers_count | integer | yes | |
| budget_minor | bigint | yes | budget allocated for the new system |
| timeline | str(30) | yes | `asap`, `within_3_months`, `within_6_months`, `within_12_months`, `exploring` |
| message | text | yes | ≤ 5000 |
| locale | str(2) | | from `Accept-Language` |
| status | str(20) | | default `new`; `new`, `contacted`, `qualified`, `won`, `lost` |
| admin_notes | text | yes | |
| handled_by_admin_id | ref → admins | yes | unconstrained (Admin is a later module) |
| ip / user_agent | str(45) / str(255) | yes | |
| ts6 | | | Index on `(status, created_at)` |

**`POST /enterprise-leads`** · guest, `throttle:guest-forms`, honeypot `website_url` · `app.v1.enterprise-leads.store` (Billing)

- Fields as in the table. Only `email` is required; everything else is optional.
- Response 201 `{"id": "01j…"}`.
- Side effects, in order:
  1. Insert with status `new`.
  2. Audit `enterprise_lead.created`.
  3. Queue `EnterpriseLeadReceivedMail` to the requester in the request locale. Subject «استلمنا طلب عرض السعر — بافو» / "We received your quote request — BAFO". The body thanks them, summarises the submitted fields and gives the support contacts.
  4. If setting `sales.leads_notify_email` (new, Billing, default `''`) is non-empty, queue `EnterpriseLeadNotificationMail` to it.

**AI assistant (built after round 1).** «مساعد بافو» collects the same fields in a chat on W44 and, on the visitor's confirmation of a summary, creates the lead through the same action (`source = ai_assistant`, same e-mails). Endpoints, stages, limits and errors: API.md §1.7 («مساعد بافو»); the ops panel shows the source and the transcript. The form stays available and is the fallback when the assistant is unavailable.

**Web (B).**

- New **W44 `/{locale}/enterprise`** (`pages/enterprise.vue`, default layout, SSR, included in `sitemap.xml`, `enterprise.*` namespace).
- Layout:
  - a hero «بافو للشركات الكبرى والجهات شبه الحكومية» with the enterprise features;
  - a form in three groups: «بيانات التواصل», «حجم المشتريات», «الأنظمة والجدول الزمني»;
  - money inputs (FQ3) with an «سنوي / شهري» toggle;
  - an ERP select («SAP، Oracle، Microsoft Dynamics، Odoo، أخرى، لا يوجد») plus an "other" text field;
  - a timeline select («فوراً، خلال 3 أشهر، خلال 6 أشهر، خلال 12 شهراً، نستكشف الخيارات»);
  - the message;
  - the honeypot.
- Labels say «(اختياري)» except the e-mail. Success state: «شكراً لكم، سنتواصل معكم خلال يومي عمل.» / "Thank you. We will contact you within two business days." (draft; the client confirms the SLA).
- The plan card CTA for a contact-only plan is **«اطلب عرض سعر» / "Request a quote"**, which links to W44, on the landing page and on W31.

**Ops panel.** See §16 (Leads).

---

## 12. E-mail delivery and previews (items 18, 19)

### 12.1 Configuration (A)

| Item | Value |
|---|---|
| `config/mail.php` | `smtp.scheme` = `env('MAIL_SCHEME') ?: (strtolower((string) env('MAIL_ENCRYPTION')) === 'ssl' ? 'smtps' : null)`. `null` or `smtp` uses STARTTLS when the server offers it (587, 2525, 2587). `smtps` is implicit TLS (465, 2465). `MAIL_ENCRYPTION` accepts `tls`, `ssl` or empty. |
| `.env.example` | `MAIL_MAILER=log`, `MAIL_HOST=`, `MAIL_PORT=2525`, `MAIL_USERNAME=`, `MAIL_PASSWORD=`, `MAIL_ENCRYPTION=tls`, `MAIL_FROM_ADDRESS="no-reply@example.com"`, `MAIL_FROM_NAME="BAFO بافو"`, `DEMO_MAIL_PREVIEW=true` (local). Placeholders only. |
| `render.yaml` | `MAIL_MAILER: smtp`, `MAIL_HOST` / `MAIL_PORT: "2525"` / `MAIL_ENCRYPTION: tls` / `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME`, with `MAIL_USERNAME` and `MAIL_PASSWORD` as `sync: false` (set in the dashboard, never in the repo), and `DEMO_MAIL_PREVIEW: "true"`. |
| `php artisan mail:test {to} {--locale=ar}` | New, Notifications module. It sends a branded test mail **synchronously** and prints `OK` or the transport exception (host, port, scheme, no password). Exit code 1 on failure. |
| Queue | Mail stays on the `mail` queue. Failures land in `failed_jobs` and the log (`stderr` on the host). |

### 12.2 Provider recipes (for DEMO.md and the client)

Render's free plan blocks outbound 25, 465 and 587 (Render changelog, September 2025). Use a 2525-family port there.

| Provider | `MAIL_HOST` | `MAIL_PORT` | `MAIL_ENCRYPTION` | Username / password | Render free |
|---|---|---|---|---|---|
| Brevo | `smtp-relay.brevo.com` | `2525` (587 elsewhere) | `tls` | SMTP login / SMTP key | yes |
| Mailgun | `smtp.mailgun.org` (EU: `smtp.eu.mailgun.org`) | `2525` | `tls` | SMTP user / password | yes |
| Resend | `smtp.resend.com` | `2587` (or `2465` + `ssl`) | `tls` | `resend` / API key | yes |
| Gmail (app password) | `smtp.gmail.com` | `587` (or `465` + `ssl`) | `tls` | Gmail address / 16-character app password | **no**: local or paid instance only |

`MAIL_FROM_ADDRESS` must be on a domain verified with the provider (SPF and DKIM), or mail lands in spam. See the open point in §22.

If a future host blocks all SMTP, Laravel's `resend` HTTP transport is the fallback (P2, needs `resend/resend-php`). It is not built now.

### 12.3 `/dev/mail-previews` (A, Notifications)

| Item | Value |
|---|---|
| Gate | `MailPreviewGate::enabled() = ! app()->environment('production') && (app()->environment('local') \|\| config('bafo.notifications.mail_preview') === true)`. The config reads `env('DEMO_MAIL_PREVIEW', false)`. When disabled, the routes are **not registered**, so the URL is 404. |
| Routes | `GET /dev/mail-previews` (index) and `GET /dev/mail-previews/{key}?locale=ar\|en` (rendered HTML). The old `/dev/mail` (local) becomes a 301 to the new index. Web middleware. Headers `X-Robots-Tag: noindex, nofollow` and `Cache-Control: no-store`. |
| Registry | `App\Modules\Notifications\Support\MailPreviewRegistry::register(string $key, string $group, Closure $factory)`, where `$factory(string $locale): Mailable \| MailMessage`. Modules register in `boot()` only when the gate is on (the ARCHITECTURE §3.4 extension-point style). Sample data is built **in memory**: no DB writes, the fake token `preview-token`, the issuer «شركة المثال للتجارة», the title «توريد أجهزة حاسب محمول». |
| Index | Groups with AR and EN links per item. **Invitations:** `invitation.non_subscriber`, `invitation.subscriber`, `invitation.sponsored`, `invitation.unknown_email`. **Account:** `otp.email_verification`, `otp.password_reset`, `otp.invitation_claim`, `team.invitation`, `account.deletion_scheduled`. **Competition notifications:** every `NotificationType` that sends mail (the existing catalogue loop), including `award.won`, `award.not_selected`, `competition.cancelled`, `competition.extended` and `competition.updated`. **Billing:** subscription and invoice types (existing), `enterprise_lead.received`, `enterprise_lead.internal`. Each row shows the subject line. |
| Demo doc | DEMO.md gains a «معاينة رسائل البريد» row with the hosted URL `https://bafo-api-demo.onrender.com/dev/mail-previews`. |

### 12.4 Invitation e-mail content (item 19)

`CompetitionInvitationMail` takes one DTO, `Competitions\Data\InvitationMailData`, built by `Services\InvitationSender` at send and at resend:

```php
final readonly class InvitationMailData {
  public function __construct(
    public string $plainToken, public string $locale,
    public InvitationMailVariant $variant,   // Subscriber | NonSubscriber | Sponsored | UnknownEmail
    public string $cta,                     // open_competition | start_trial | subscribe | create_account | open_invitation
    public string $issuerName, public bool $issuerVerified,
    public string $direction, public string $title, public string $referenceNo,
    public string $categoryName, public string $regionName,
    public ?string $opensAt, public string $closesAt,          // formatted, Asia/Riyadh, in $locale, with «بتوقيت الرياض»
    public ?string $startPrice, public ?string $minStep,       // formatted ر.س / SAR, or "0.5%"; null when not set
    public array $ruleLines,                                   // RulesSummary subset: visibility, auto_extend, issuer_blind_participant, timing_changes
    public ?string $contactName, public array $support,        // AppConfig support e-mail and phone
  ) {}
}
```

**Variant selection:**

| Variant | Condition | CTA |
|---|---|---|
| `Sponsored` | a reserved pass exists for the invitation | `open_invitation` |
| `Subscriber` | the invitation has an organisation **and** `AccessPolicy::canIssue(org)` | `open_competition` |
| `NonSubscriber` | the invitation has an organisation without a current plan | `start_trial` if the org's `trial_available`, else `subscribe` |
| `UnknownEmail` | no organisation | `create_account` |

**Layout** (markdown mailable, shared theme, `dir="rtl"` for `ar`, IBM Plex Sans Arabic stack). Strings live in `lang/*/competitions.php` under `mail.invitation.*`.

1. **Subject.** «دعوة من :issuer للمشاركة في :competition_type: :title» / ":issuer invites you to a :competition_type: :title".
2. **Header.** The BAFO logo, plus the tagline «أفضل عرض نهائي» / "Best and Final Offer".
3. **Greeting.** Named or generic (existing keys).
4. **Intro.** «تدعوكم :issuer للمشاركة في :competition_type «:title» على منصة بافو.» / ":issuer invites you to take part in the :competition_type “:title” on BAFO."
5. **Details table «تفاصيل المنافسة» / "Competition details".** Rows:
   - الجهة الداعية / Inviting organisation (with «موثّقة» when verified);
   - النوع / Type, with the rule («مناقصة · الأقل سعراً يفوز»);
   - الرقم المرجعي / Reference;
   - الفئة / Category;
   - المنطقة / Region;
   - يبدأ استقبال العروض / Offers open («فور النشر» when null);
   - يُغلق / Closes;
   - سعر السقف (tender) or سعر الافتتاح (auction) / Ceiling price or Opening price, only when set;
   - الحد الأدنى للتحسين / Minimum improvement, only when set.
6. **Key rules.** Bullets from `ruleLines`.
7. **Variant block:**
   - **Subscriber:** «منشأتكم مشتركة في بافو، ويمكنكم الانضمام مباشرة.» / "Your company has an active BAFO subscription, so you can join directly." Button «فتح المنافسة» / "Open the competition".
   - **NonSubscriber:** «يتطلب قبول الدعوة والدخول في المنافسة اشتراكاً فعّالاً في بافو. ابدؤوا الفترة التجريبية المجانية أو اشتركوا، ثم انضموا قبل إغلاق المنافسة.» / "Accepting the invitation and entering the competition requires an active BAFO subscription. Start the free trial or subscribe, then join before the competition closes." Button «ابدأ الفترة التجريبية المجانية» / "Start free trial", or «اشترك وانضم» / "Subscribe and join".
   - **UnknownEmail:** the same text, preceded by «أنشئوا حساب منشأتكم في بافو، » / "Create your company account on BAFO, ". Button «أنشئ حساباً وابدأ الفترة التجريبية» / "Create an account and start the free trial".
   - **Sponsored:** «تغطي :issuer رسوم مشاركتكم في هذه المنافسة، فلا تحتاجون إلى اشتراك للانضمام إليها. تنطبق التغطية على هذه المنافسة فقط.» / ":issuer covers your participation fees for this competition, so you do not need a subscription to join it. The coverage applies to this competition only." Button «فتح الدعوة» / "Open the invitation".
8. «يمكنكم الانضمام في أي وقت حتى إغلاق المنافسة.» / "You can join at any time until the competition closes."
9. «قد تطرأ تعديلات في وقت المنافسة، لذا نأمل متابعة الإشعارات.» (emphasised).
10. The decline link (existing).
11. **Footer.** «هذه الدعوة شخصية، يُرجى عدم إعادة توجيهها.» / "This invitation is personal; please do not forward it.", the support contacts and «© بافو».

Every button links to `{WEB_URL}/{locale}/invitations#t={token}`. The token is **only** in the fragment (D11). W03 routes by the lookup result: register → trial, login, or open. No offer amounts appear (D-R1-15).

---

## 13. Brand and UI details (items 3, 7, 13, 15, 17b, 20, Extra)

### 13.1 Brand chevrons and the direction chip (item 3)

- **Web.** New `components/app/BrandChevron.vue`, with props `shape: 'down' | 'up'`, `tone: 'green' | 'red'`, `size` and `label?`. It is an SVG with the geometry of `icon_master.svg`: the down chevron is heavier (stroke 32/200), the up chevron lighter (22/200), each centred in its own `0 0 200 200` box. It is **never mirrored** in RTL.
- **Colours (web).** Green is `--color-green-500` `#0E9F6E`, or `--color-green-bright` `#16C27E` in dark mode. Red is `--color-red-500` `#B3261E`, or `--color-red-300` `#EB6B5D` in dark mode.
- **Colours (mobile).** The same values: `BafoTokens` brand green and red in light mode, `BafoDerivedColors.darkGreen` and `darkRed` in dark mode.
- **Mobile.** `lib/widgets/brand_chevron.dart` is a `CustomPainter` with the same geometry and colours.

`DirectionChip` (web `components/competitions/DirectionChip.vue`, mobile `widgets/competition_chips.dart`):

- Tender: `BrandChevron down green` + «مناقصة · الأقل سعراً يفوز».
- Auction: `BrandChevron up red` + «مزايدة · الأعلى سعراً يفوز».
- The neutral container stays.

SCREENS S2 is amended: "Direction chip: the logo chevron in brand colour (green-down tender, red-up auction); red is allowed for this brand chevron."

### 13.2 Chevrons next to prices (item 13)

New `components/competitions/PriceChevron.vue` (web) and `PriceChevron` (mobile). It takes `direction` and `isBest: boolean | null`:

| Direction | Price row | Chevron |
|---|---|---|
| tender | best (rank 1 / leading / lowest) | green **down** |
| tender | any other (higher) | red **up** |
| auction | best (rank 1 / leading / highest) | green **up** |
| auction | any other (lower) | red **down** |
| any | `isBest` null (unknown to the viewer) | none |

**Where:**

- participant ladder (`components/live/Ladder.vue`);
- the leading amount (when `show_prices`);
- `MyOfferCard` (from `is_leading`);
- issuer `RankingTable`, `StandingsTable`, `AwardWorkspace`;
- the report table and bars (§15);
- mobile live widgets, M46, M47 and M48;
- the PDF ranking table (inline SVG).

**Not on** the start price, the my-offers history or input fields. Each chevron has an accessible label: «أفضل سعر» / "Best price", or «ليس أفضل سعر» / "Not the best price".

SCREENS S2 "Price movement" and "Red" rows are amended accordingly. The not-leading standing banner stays amber.

### 13.3 Copy changes (items 7, 17b)

| Key | New AR | EN |
|---|---|---|
| web `rules.min_step.none` (and any ARB equivalent C finds) | **بدون حد أدنى** | No minimum |
| invite picker | §7.3 | §7.3 |

### 13.4 Theme light / dark / system (item 20)

- **Web (B).** `dark_mode` is true, and `useTheme()` already handles cookie, SSR and `data-theme`. Work for this round:
  1. Add the theme switch to the landing `Header.vue` and to W28 Account as «المظهر: فاتح / داكن / حسب النظام» / "Appearance: Light / Dark / System".
  2. Run a dark-mode audit of every core page, including the new W44 and W45, the charts, the chevrons and the e-mail-preview-free pages.
  3. Check that dark surfaces use the brand dark tokens (`#14161B` page, `#1C1F26` surface).
  4. Use the white wordmark (`arabic_wordmark_white.png` or the inline SVG) on dark.
  5. Run an axe check in both themes.
- **Mobile (C).** New `ThemeCubit` (`lib/core/theme/theme_cubit.dart`), persisted as `PreferenceKeys.themeMode = 'bafo.theme_mode'` (added to `PreferenceKeys.all`; values `system`, `light`, `dark`; default `system`). `app.dart` uses `themeMode` from the cubit, with `theme` light and `darkTheme` from the existing `darkScheme`. New **M62 Appearance sheet**, reached from the Account hub «التطبيق» section row «المظهر», gated by `Feature.darkMode`. Audit every core screen in dark mode (status bar style, logo variant `logo_arabic_lockup_dark.png`, chips, charts and chevrons). RELEASE_SCOPE §4.1 "Theme" row is amended.

### 13.5 Minimum participants = 2 (item 15)

| Where | Change | Owner |
|---|---|---|
| `RulesValidator` R13 | range 2–50 | A |
| `CatalogReferenceSeeder::TIER_PRESETS['simple']` | `min_participants` 1 → **2** (both directions; it runs on every boot) | A |
| `CompetitionPresetFactory` | 1 → 2 | A |
| Migration §4 | drafts below 2 → 2 | A |
| Admin preset form | min 2 | A |
| Web `StepParticipants.vue` counter, `StepReview.vue`, publish error copy | «أضف مدعوَّين على الأقل» (the existing plural key already yields this for 2); verify that no hard-coded 1 or 3 remains | B |
| Mobile `core/models/rules.dart` | default and fallback `minParticipants` 1 → **2** | C |
| FAQ and landing | no number is stated today; nothing to change | – |

### 13.6 Tagline at the top (Extra)

- **Web.** `components/landing/Header.vue` shows `AppTagline` next to the logo (≥ 768 px), and under the logo as a single line below that.
- **Web hero.** `Hero.vue` gets the eyebrow «أفضل عرض نهائي · Best and Final Offer», localised so only the current language shows, using `AppTagline`.
- **Mobile.** The welcome or onboarding screen shows the tagline under the logo at the top.
- The footer keeps it.

---

## 14. Sponsorship in core (item 22)

| Layer | Change |
|---|---|
| Flag | `sponsorship = sponsorship.enabled` (default true) in both scopes (§3). |
| Organisation gate | `sponsorship_enabled` default true (§4, D-R1-13). |
| Mode | Core uses `PUT …/sponsorship {mode: all \| none}`. Mode `selected` or a non-null `max_passes` in core → 422 `errors.feature_disabled_field` (`advanced_rules`). Existing records keep their mode. |
| Per-invitation `sponsored` | In core it is ignored when mode is `all`. Sending `sponsored = true` while mode is `none` → 422 `errors.feature_disabled_field`. In full it works as today. |
| Checkout | Unchanged (`intent: publish \| invite`). The voucher exception is D-R1-16. |
| Web (B) | Wizard step 4 gets a «تغطية رسوم المشاركة» card, shown when `flags.sponsorship && organization.features.sponsorship_enabled`. It holds the switch **«تغطية رسوم المشاركة للمدعوين» / "Cover participation fees for invitees"**, with the hint «تدفع رسوم مشاركة كل مدعو ليس لديه اشتراك فعّال ({price} ر.س غير شامل الضريبة لكل مدعو). من لديه اشتراك لا يُحتسب. التصاريح غير المستخدمة تُعاد إليكم رصيداً بعد الإغلاق.» / "You pay the participation fee of each invitee without an active subscription ({price} SAR excl. VAT each). Invitees with their own subscription are not charged. Unused passes are returned to you as credit after closing." Below it, the live `QuoteSummary`. Step 5 shows the fees card and «ادفع وانشر» / "Pay and publish" when `passes_to_buy > 0`. W17 `SponsorshipCard.vue` shows the same switch for invite-more. The per-row switch is shown only when `advanced_rules`. `CouponField` is shown on checkout when `GET /billing/vouchers` returns an active voucher, even with `coupons` off. |
| Mobile (C) | Read-only: the issuer sees the coverage counters (M41) and the invitee sees «رسوم مغطّاة» (existing). Purchase is web-only (SCREENS §3.2). |

---

## 15. Result report charts (item 14)

### 15.1 API (A, Bidding)

**`GET /competitions/{competition}/report/data`** · issuer · `app.v1.competitions.report.data`

- Available after the first close; otherwise 409 `report_not_available`.
- Follows the issuer view, so it is always `full` after close.

```json
{
  "direction": "tender", "currency": "SAR", "start_price_minor": 25000000,
  "opened_at": "…", "closed_at": "…",
  "final_ranking": [
    {"participant_id": "01j…", "alias_no": 3, "organization": {"id": "…", "name": "…"},
     "rank": 1, "amount_minor": 9800000, "first_amount_minor": 11000000, "change_ratio_bps": 1090,
     "offers_count": 6, "reached_at": "…", "is_best": true, "awarded": false}
  ],
  "series": [
    {"participant_id": "01j…", "alias_no": 3, "points": [{"t": "…", "amount_minor": 11000000, "improved_best": true}]}
  ],
  "extensions": [{"at": "…", "kind": "auto", "new_close_at": "…"}],
  "summary": {"offers_count": 17, "participants_joined": 4, "participants_with_offers": 3,
              "improvement_vs_start_bps": 6080, "best_improvements_count": 6, "extension_count": 1}
}
```

- `series` holds non-voided offers in `seq` order, up to 10 000 points. Beyond that, `meta.truncated = true`, and per participant the first, last and every `improved_best` point are kept.
- `ReportGenerator` (the PDF) uses the same builder: `Bidding\Services\ReportData`.

### 15.2 Web (B)

New **W45 `/dashboard/competitions/{id}/report`** (issuer, the «التقرير» / "Report" tab after close) with a segmented view switch. The choice is remembered in `localStorage['bafo_report_view']`, wrapped in try/catch.

| View | Content |
|---|---|
| «جدول الملخص» / Summary table | Summary tiles, then the final ranking table (rank, name, alias, final amount with `PriceChevron`, first amount, improvement %, offers, reached at in Riyadh time). |
| «رسم الأعمدة» / Bar chart | Horizontal bars, best first (tender ascending, auction descending). The best bar is brand green and the others neutral grey, each with `PriceChevron`. Values use `<bdi>` with tabular figures. The axis is in SAR. |
| «الخط الزمني» / Timeline | A step-after line per participant: x is time from open to close (Riyadh ticks), y is the amount. The start price is a dashed reference line and extensions are dashed vertical markers. Up to 8 series are shown at once; the legend toggles the rest. The best line is emphasised. Points are keyboard-focusable and show a tooltip. |

Implementation:

- Inline-SVG Vue components (`components/report/{ReportSummary,ReportBarChart,ReportTimelineChart}.vue`). **No charting library** (consistent with RELEASE_SCOPE §6.3 performance rules).
- Width comes from `ResizeObserver`.
- The categorical palette is 8 CSS tokens `--chart-1..8`, validated for 3:1 contrast against both light and dark surfaces.
- Each chart is a `<figure>` with a `<figcaption>` and a `<details>` data-table fallback.
- The PDF button (`ReportButton.vue`) stays on the page.

### 15.3 PDF and mobile

- **PDF (A).** `bidding::pdf.report` gains a «الرسوم البيانية» / "Charts" section after the final ranking:
  - The **bar chart** is built as an HTML table with percentage-width bars. mPDF renders it reliably.
  - The **timeline** is a server-built SVG (`Bidding\Support\ReportTimelineSvg`): polylines, axes and reference lines only, with **no text inside the SVG** because mPDF handles Arabic SVG text poorly. It is embedded as `<img src="data:image/svg+xml;base64,…">`, with the legend and axis labels in HTML underneath.
  - Price chevrons in the ranking table are small inline SVG images.
- **Mobile (C).** M48 (issuer result) gets a «التقرير» section with two segments, «الملخص» (list) and «الأعمدة» (a `CustomPainter` bar chart). The timeline is web and PDF only in this round.

---

## 16. Ops panel (`/admin`) in core (consolidated, A)

| Change | Detail |
|---|---|
| New resource **Leads** (`EnterpriseLeadResource`) | OpsSurface `EnterpriseLeads` (**inCore**). Nav group Customers · العملاء, label «العملاء المحتملون» / "Leads", with a badge for the count of `new`. List: created_at (Riyadh), company, contact, e-mail, phone, ERP, procurement value plus period, timeline, status. Filters: status, ERP, timeline. View: every field and the message. Actions: «تغيير الحالة» (status plus admin notes; sets `handled_by_admin_id`, audited). No create or delete. |
| Competition view | `CompetitionExtend` → **inCore** (Extend action). `CompetitionExtensions` relation manager → inCore. `CompetitionSponsorship` → inCore. New read-only **Q&A** relation manager (`CompetitionComments`, inCore): body, author organisation, visibility, created_at. |
| Billing group | `Payments` (read) and `Sponsorships` (with Issue voucher) → **inCore**. Plans, Coupons, Vouchers and Invoices stay full. |
| Organizations | The core Features form shows **auction and sponsorship** switches. `OrganizationAdvancedFeatures` now covers only `api_enabled`. |
| Settings (core groups) | «التطبيق» adds `sales.leads_notify_email`. A new core group «رعاية المشاركة» shows `sponsorship.enabled`, `sponsorship.pass_price_tender_minor` and `sponsorship.pass_price_auction_minor` (moved out of `AdvancedSettings`). |
| Dashboard | New counter «طلبات عروض أسعار جديدة» (count of `new` leads), in core. |
| Tests | `OpsPanelScopeTest` updated: the core sidebar is now Dashboard; Customers: Organizations, Users, Leads; Competitions; Billing: Subscriptions, Payments, Sponsorships; Settings. Plus the Leads resource CRUD, status action, Extend in core, and the Q&A relation manager. |

Labels follow the existing AR-default rule. New keys go in `lang/{ar,en}/admin.php` under `leads.*`, `competition.qa.*` and `settings.sponsorship.*`.

---

## 17. Item 21: Forsa research (findings and recommendation)

**Findings** (web research, 13 October 2026):

| Question | Finding |
|---|---|
| Which platform is "فرصة / Forsa"? | **Forsah** (`forsah.sa`) is run by the **Human Resources Development Fund (HRDF / هدف)** under its "Nine Tenths / تسعة أعشار" programme, not by Monsha'at. Buyers post purchase requests or tenders, and verified SME suppliers submit price quotes. HRDF reports more than 38,000 registered suppliers and more than SAR 5 bn in facilitated opportunities. |
| Monsha'at's related service | **Jadeer / جدير**: a Monsha'at SME prequalification service that links qualified SMEs to procurement opportunities. Large buyers (for example SABIC, Zain KSA and New Murabba) use Jadeer's database **through signed agreements with Monsha'at**, not through a self-serve integration. |
| Public API? | **None found**, for Forsah or for Jadeer. No developer documentation or API endpoints are published. The `forsah.sa` site is a closed web app. |
| Export or open data? | No supplier export. Monsha'at's open-data portal publishes statistical datasets; its only real-time API covers enterprise statistics by year and quarter, not supplier records. The catalogue lists a "tenders, contracts and purchases" category but no supplier directory. |
| Can we scrape it? | No. It is out of scope and legally unsafe: supplier contact details are personal data under the Saudi Personal Data Protection Law (PDPL), and the platforms' terms do not grant reuse. |

**Recommendation (binding for this round):**

1. **Do not integrate.** Build nothing that calls Forsah or Jadeer.
2. The practical path is a **CSV/XLSX import into the issuer's supplier book** (§10.4, flag `supplier_import`, core). Issuers export or copy their own supplier lists from any source they are entitled to use (their ERP, Forsah opportunity responses they received, spreadsheets) and import them with specialties and tags.
3. If the client has, or obtains, an official data-sharing agreement with HRDF (Forsah) or Monsha'at (Jadeer), we scope a connector in Phase 2 next to the ERP connectors. The import format above stays the canonical intake.

Sources:

- [HRDF: Forsah tender management](https://www.hrdf.org.sa/en/products-and-services/programs/establishments/other/nine-tenths-program/forsah-tender-management/)
- [HRDF Forsah user guide (PDF, AR)](https://www.hrdf.org.sa/media/npohhxqw/دليل-المستخدم-تسعة-اعشار-فرصة.pdf)
- [Mubasher: HADAF Forsah opportunities over SAR 5 bn](https://en.sharikatmubasher.com/media-hub/news/21535854/hadaf-forsah-platform-facilitates-opportunities-worth-over-sar-5-bn)
- [Mubasher: Forsa allocates SAR 500 mn for SMEs](https://sharikatmubasher.com/news/article/21389227/forsa-allocates-sar-500-mn-for-saudi-smes-in-2023)
- [Arab News: Forsah registers over 9,000 SMEs](https://www.arabnews.com/saudi-arabia/forsah-platform-registers-over-9000-saudi-smes-1650086)
- [Monsha'at: open data](https://monshaat.gov.sa/en/node/12825)
- [Monsha'at: suppliers management toolkit](https://monshaat.gov.sa/en/node/13300)
- [Monsha'at: Jadeer agreement with New Murabba](https://monshaat.gov.sa/en/node/463326)
- [Zain KSA: Jadeer agreement](https://sa.zain.com/about/?p=15610)

Sources for the §12.2 SMTP note:

- [Render changelog: free web services and outbound SMTP](https://render.com/changelog/free-web-services-will-no-longer-allow-outbound-traffic-to-smtp-ports)
- [Render docs: free instances](https://render.com/docs/free)

---

## 18. Consolidated contract additions

### 18.1 Error codes (CONVENTIONS §8)

| Code | HTTP | Module (lang file) | Meaning | AR / EN |
|---|---|---|---|---|
| `results_hidden_until_close` | 409 | Bidding | Export or results while the issuer is blind | «تظهر النتائج بعد إغلاق المنافسة.» / "Results are available after the competition closes." |
| `qa_closes_at_invalid` | 422 | Competitions | Q&A closing date out of bounds (`details.max`) | «اختر موعداً بعد الآن وقبل :max.» / "Choose a time after now and before :max." |
| `no_vendors_matched` | 422 | Competitions | Invite-from-vendors expansion is empty | «لا يوجد موردون مطابقون لم تتم دعوتهم بعد.» / "No matching suppliers left to invite." |
| `vendor_tag_limit_reached` | 422 | Integrations | Tag limits (200 per organisation, 20 per vendor) | «بلغتم الحد الأقصى للوسوم.» / "You reached the tag limit." |
| `plan_contact_only` | 422 | Billing | Checkout of the enterprise plan | «هذه الباقة بعرض سعر خاص، اطلبوه من صفحة الشركات.» / "This plan is quote-based; request a quote from the enterprise page." |
| `comments_closed` (amended) | 409 | Competitions | Now also after `qa_effective_closes_at`; `details.closes_at` | «أُغلقت غرفة الأسئلة.» / "The Q&A room is closed." |
| `invalid_state_transition` on extend (amended) | 409 | Competitions | Not scheduled or live | – |

### 18.2 Settings (ARCHITECTURE §15.3)

| Key | Owner | Default | Admin group (core) |
|---|---|---|---|
| `competitions.invite_cutoff_minutes` | Competitions | **0** (was 60) | advanced (full) |
| `competitions.qa_max_days_after_close` | Competitions | 14 | advanced (full) |
| `sales.leads_notify_email` | Billing | `''` | «التطبيق» (core) |
| `sponsorship.enabled`, `sponsorship.pass_price_*` | Billing | unchanged | «رعاية المشاركة» (core) |

### 18.3 Environment

`MAIL_ENCRYPTION` and `DEMO_MAIL_PREVIEW` are new. All other mail keys are standard (§12.1). `render.yaml` is updated as in §12.1.

### 18.4 Notifications catalogue (ARCHITECTURE §11.3)

| Type | Change |
|---|---|
| `competition.invited` | param `requires_plan` → `body_plan_suffix` |
| `competition.updated` | + invitee organisation users; `schedule` bypasses the throttle; mail for schedule changes while scheduled |
| `competition.extended` | + invitee organisation users; manual and admin also by mail |
| `comment.created` | recipients and `params.kind` per §9.2 |

### 18.5 Realtime (ARCHITECTURE §9.3 / API.md §5)

| Event | Change |
|---|---|
| `live.updated` | `last_change.signal`; issuer snapshot `issuer_view`, `activity` and `metrics.best_improvements_count`; blind nulls |
| `offer.accepted` | `improved_best`; anonymised while blind |
| `comment.created` | private threads go only to the asker's channel |
| `qa.changed` (new) | issuer channel and all participant channels, `{competition_id, comment_id, server_time}` |

### 18.6 Endpoints added or changed (API.md)

| Endpoint | Section |
|---|---|
| `POST …/extend` (scheduled + live; core) | §8.2 |
| `GET/POST …/comments` (invitees, visibility), `PATCH …/comments/{comment}`, `PUT …/qa` | §9.2 |
| `GET/POST/PATCH/DELETE /vendor-tags…`, `GET/POST/PATCH /vendors` (tags, filters) | §10.2 |
| `POST …/invitations/from-vendors` | §10.2 |
| `GET /vendors/imports/template`, `POST /vendors/imports`, `GET /vendors/imports/{job}` | §10.4 |
| `GET /plans` (enterprise, `is_contact_only`), checkout → `plan_contact_only` | §11.2 |
| `POST /enterprise-leads` | §11.2 |
| `GET …/report/data` | §15.1 |
| `GET …/live`, `GET …/offers`, `GET …/offers/log`, `POST …/offers` (signals, blind) | §5.2, §6.1 |
| `POST /invitations/lookup` (`requires_subscription`), `access.cta`, Home alert `invitations_waiting_plan` | §7.1 |
| `GET /app-config` (23 flags) | §3 |

---

## 19. Tests and verification

### 19.1 API (A): `scripts/test-api.sh r1a …`

| File (new unless noted) | Must prove |
|---|---|
| `tests/Feature/Bidding/IssuerBlindVisibilityTest.php` | While live and blind:<br>• `GET …/live` (issuer): `issuer_view`, `ranking = []`, `leader`/`reserve_met`/`improvement_vs_start_bps` null, counts and `activity` present;<br>• `GET /competitions/{id}` and the issuer list: `leading_amount_minor` null;<br>• `GET …/offers` returns `[]` with `meta.issuer_view`;<br>• `GET …/offers/log` has participant and amount null and `improved_best` set;<br>• broadcast payloads (`Event::fake`, assert `broadcastWith`) of `IssuerLiveUpdated` and `OfferAcceptedBroadcast` contain no amount, organisation or alias.<br>After close everything is revealed. A competition cancelled from live stays blind. The `live` option shows amounts (full). In core, `rules.issuer_live_visibility = live` → 422 `errors.feature_disabled_field`. In full scope: webhooks hidden while blind, and exports → 409 `results_hidden_until_close`. Sealed behaviour is unchanged. |
| `tests/Feature/Bidding/LiveSignalsTest.php` | A dataset over `rank_visibility` {full, leading_flag, none} × scenario {first offer, take lead, keep lead, not leading, lost lead} checks the per-recipient participant `signal`. Issuer `best_improved` and `offer_no_improvement`. The `POST …/offers` response `last_change.signal`. A replay gives `snapshot`/null. `GET …/live` gives null. Initial, sealed and BAFO stages give null. |
| `tests/Feature/Competitions/JoinAnytimeTest.php` | Join and invite after open. Join after an **auto** extension beyond the original scheduled close. At or after the effective close → 409 `join_deadline_passed`. `invitation_cutoff_at` equals `effective_close_at` after auto, manual and admin extensions. The final window no longer moves the cutoff. The migration backfill. |
| `tests/Feature/Competitions/InviteeWithoutPlanTest.php` | Three paths: registered before the invite, registered after with the same e-mail (synchronous binding at verification), and claim by token with a different e-mail. Each gives `GET /competitions?role=participant` with `access.state = plan_required` and `access.cta` (`start_trial` / `subscribe`), Home `invitations_waiting_plan` first, binding at login, lookup `requires_subscription`, and the `competition.invited` `requires_plan` suffix. |
| `tests/Feature/Competitions/EditAfterPublishTest.php` | The EDITABLE matrix of §8.1. `competition.updated` and `competition.extended` reach invitee users. Mail for schedule changes and manual extension. Extend while scheduled (`scheduled_close_at` moved) and while live, in core. |
| `tests/Feature/Competitions/QaRoomTest.php` | Read and post matrix (issuer, participant, invitee sent/viewed, declined, outsider → 404). Private by default. Public reply publishes the thread. PATCH visibility. Author projection per viewer (no alias for others). `PUT …/qa` permission (`manage_all` only) and bounds. Posting after `qa_effective_closes_at` → 409. A null closing date follows extensions. Realtime audiences (private only to the asker). Notifications per §9.2. Throttle. |
| `tests/Feature/Competitions/RulesRoundOneTest.php` | R13 2–50. R22. The simple presets carry min 2. `rules_summary` ends with `timing_changes` for every viewer, plus the blind lines. |
| `tests/Feature/Integrations/SupplierBookTest.php` | Tag CRUD and limits. Vendor `tag_ids`/`new_tags`. Filters by tag and category. Invite from vendors with skips and `no_vendors_matched`. Core-scope access to `/vendors*`. Hidden fields in core still accepted only when `integrations_api` (or kept unchanged). |
| `tests/Feature/Integrations/SupplierImportTest.php` | Template, validate and commit in core under `supplier_import`; the `tags` column; phone normalisation. |
| `tests/Feature/Billing/EnterpriseLeadTest.php` | Validation, honeypot, throttle, the stored row, the requester mail (locale) and the internal mail (when the setting is set). `GET /plans` lists the enterprise plan in both scopes. Checkout → `plan_contact_only`. The six features on each plan. |
| `tests/Feature/Billing/SponsorshipCoreTest.php` | The flag in core. Mode `all` works end to end (quote, checkout publish, join with a pass). `selected` and `max_passes` → 422 in core. Voucher redemption in core (D-R1-16). Campaign coupon → 404 in core. |
| `tests/Feature/Notifications/MailPreviewTest.php` | The gate matrix: production → 404 even with the flag; staging + flag → 200; staging without the flag → 404; local → 200. Every registry key renders in AR and EN. `X-Robots-Tag`. `/dev/mail` → 301. |
| `tests/Feature/Competitions/InvitationMailTest.php` | The variant selection table. Every detail row present. Variant text and CTA. The token only in the fragment. No offer amounts. RTL for AR. The `timing_changes` sentence. |
| `tests/Feature/Platform/MailConfigTest.php` | `MAIL_ENCRYPTION=ssl` → `smtps`, `tls`/empty → null scheme. `mail:test` succeeds with the array transport and fails with exit 1 on a bad host (fake). |
| `tests/Feature/Bidding/ReportDataTest.php` | Shape, issuer only, 409 before close, truncation, and the PDF contains the charts section (HTML assertion on the rendered view). |
| `tests/Feature/Platform/ReleaseScopeTest.php` (amend) | 23 flags and the new core values. |
| `tests/Feature/Admin/OpsPanelScopeTest.php` (amend), `tests/Feature/Admin/EnterpriseLeadResourceTest.php` | §16. |

Also run `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G` and `php artisan route:list --path=api` (names as in §18.6).

### 19.2 Web (B)

| Area | Tests (Vitest unit/nuxt; Playwright smoke where noted) |
|---|---|
| Signals | `useLiveSignals`: mapping table §6.2, debounce priority, mute persistence (storage throws → defaults), no sound on REST snapshots or `v ≤ lastAppliedV` |
| Visibility | StepRules card: R22 disabling, `must_beat` auto-switch, tier «مخصّص» badge; `LiveConsole` blind panel renders without a ranking |
| Chevrons | `BrandChevron` and `PriceChevron` rule table; `DirectionChip` tender/auction |
| Invitations | `AccessStateCard` CTAs by `access.cta` and permission; Home alert; W03 hint |
| Q&A | store and components: visibility chips, reply visibility, invitee composer note, settings card only with `can_manage_qa` |
| Supplier book | tags filter state, «دعوة الكل» call and toast; import dialog flow (mocked job) |
| Plans / enterprise | PlanCard contact-only CTA; W44 form validation and payload; sitemap contains `/ar/enterprise` |
| Report | chart helpers (scales, step series, best-first ordering per direction); view switch persistence |
| Theme | flag on → `data-theme` follows the preference; landing switch |
| Copy | snapshot keys for §7.3 and §13.3 |
| Playwright smoke | landing header shows the tagline; W44 submits (API mocked); issuer blind console; dark mode screenshot of W10 |

### 19.3 Mobile (C)

`flutter analyze` must report 0 issues, and `flutter test` must be green with the following tests.

| Test | Must prove |
|---|---|
| `test/core/config/feature_flags_test.dart` | 23 keys, `supplierImport`, the new core values |
| `test/core/theme/theme_cubit_test.dart` | Persistence and default system |
| `test/core/feedback/live_feedback_service_test.dart` | Fake player and haptics, mute |
| `features/live/live_room_bloc_test.dart` | Signal applied once per `v`; none on resync |
| `features/issuer/issuer_screens_test.dart` | Blind M46 panel, M63 extend sheet, M64 Q&A settings |
| `features/participant/participant_screens_test.dart` | `plan_required` info card without a link |
| `features/qa/qa_screen_test.dart` | Invitee access, visibility chips |
| `widgets/brand_chevron_test.dart` | Direction chip and price chevron |
| `core/models/rules_test.dart` | Min participants default 2 |
| Wizard | Visibility radios and R22 |

### 19.4 Demo data (A): `demo:ensure` additions (idempotent)

- One live demo competition in **blind** mode with offers. The existing live demo stays `live` for comparison, labelled in DEMO.md.
- One Q&A private thread and one public thread.
- An issuer supplier book with 3 tags («كهرباء», «تقنية», «مقاولات»), 8 vendors and categories.
- One `enterprise_leads` sample (status `new`).
- One organisation with a pending invitation and no plan, to demo item 1 (credentials in DemoSeeder constants and DEMO.md).

### 19.5 Manual acceptance (lead, on the local stack, then hosted)

1. A supplier without a plan sees the invitation, starts the trial from the card and joins.
2. The issuer console stays blind during live, and prices are revealed at close.
3. The sounds play on lead changes (web and Android emulator).
4. Join after start works.
5. Extend while scheduled and while live notifies participants and invitees.
6. The Q&A round trip covers private, public and an invitee question.
7. Invite a tag group in one click.
8. The enterprise form leads to the ops panel Leads item and the confirmation e-mail.
9. `/dev/mail-previews` shows every e-mail (hosted).
10. `mail:test` succeeds against the chosen provider (hosted).
11. Dark mode works on web and mobile.
12. The report has three views and the PDF has charts.

---

## 20. Work packages and order

Sizes: S ≤ 1 day, M 2–3 days, L 4–5 days. **Day 1:** A publishes the migrations and the resource shapes (fixtures). B and C start from §5–§15 shapes immediately.

| Order | A (API + ops + mail) | B (web) | C (mobile) |
|---|---|---|---|
| 1 | Flags (§3), migrations (§4), settings, seeders: presets min 2, plan features, enterprise plan (S) | Types and fixtures for every new shape; flags (S) | Models and flags (`AppConfig`, `Rules`, `ParticipationAccess.cta`, snapshot `signal`/`issuer_view`/`activity`, `Comment.visibility`) (S) |
| 2 | Blind visibility plus signals (§5, §6.1) (L) | Chevrons, direction chip, copy changes, tagline, min-2 copy (S) | Chevrons, direction chip, copy, tagline, min 2 (S) |
| 3 | Join any time plus invitation hardening, `access.cta`, Home alert, lookup flag (§7) (M) | Visibility card (§5.3) plus blind console (§5.4) (M) | Blind M46/M38, signals, sounds, haptics (§6) (M) |
| 4 | Extend in core plus edit notifications (§8) (S) | Signals, sounds, generator script (§6) (M) | `plan_required` info, join copy (§7) (S) |
| 5 | Q&A (§9) (L) | Invitation CTAs, W03, Home alert; edit and extend UI (§7, §8) (M) | Q&A (§9) (M) |
| 6 | Mail config, `mail:test`, invitation mail variants, preview registry (§12) (M) | Q&A (§9) (M) | Extend sheet M63 (§8.2) (S) |
| 7 | Sponsorship core plus voucher exception (§14) (S) | Sponsorship switch (§14) (S) | Theme M62 plus dark audit (§13.4) (M) |
| 8 | Supplier book, tags, invite-from-vendors, import (§10) (M) | Supplier book W25, picker, import (§10) (L) | M40 vendors segment with tags (§10.3) (S) |
| 9 | Enterprise leads plus mails (§11.2) (S) | Plans plus W44 enterprise (§11) (M) | M48 report table and bars (§15.3) (S) |
| 10 | Report data plus PDF charts (§15) (M) | W45 report views (§15.2) (L) | Wizard visibility radios (§5.3) (S) |
| 11 | Ops panel core changes (§16) (M) | Theme (§13.4) and the dark audit (M) | – |
| 12 | Demo data, DEMO.md rows, render.yaml (§19.4) (S) | Playwright smoke (S) | `flutter analyze` and `flutter test` green (S) |

Shared-file rule (CONVENTIONS §1): each owner appends to locale files and does not rewrite others' keys. A owns `lang/*`. B owns `i18n/locales/*`. C owns the ARB files.

---

## 21. Fold-back list for the contract files (architect, after the round)

| File | Fold in |
|---|---|
| RELEASE_SCOPE.md | §3 (flag table, 23 keys, mobile and ops rows), §16 (ops core sidebar), §5 nav (vendors), §6.1 row 6 (plans with all features plus enterprise), §4.1 theme and extend rows |
| ARCHITECTURE.md | §5.4 (`vendor_tags`, `vendor_tag`), §5.5 (`issuer_live_visibility`, `qa_closes_at`, `comments.visibility`/`answered_at`), §5.6 (`offers.improved_best`), §5.7 (`plans.is_contact_only`, `enterprise_leads`), §6.2 (cutoff = close), §7.2 (R13, R22, derived cutoff), §7.9 (issuer view table of §5.2), §7.10 (signals), §7.14 (charts), §7.17 (extend while scheduled), §8.3 (extend states, Q&A actors), §8.4 (`cta`), §9.3 (events §18.5), §10 (`UserLoggedIn`, `AttachPendingInvitations` synchronous), §11.1 (D-R1-15 exception), §11.3–11.5 (§18.4, invitation mail variants), §15.2–15.3 (§18.2–18.3), §16 (§16 here) |
| API.md | everything in §18.6, plus the resource shapes of §5.2, §6.1, §9.2, §10.2, §11.2 and §15.1 |
| CONVENTIONS.md | §8 error codes (§18.1) |
| SCREENS.md | S2 (§13.1–13.2), W18 (invitees, visibility), W19 (blind console, sounds), W25 (supplier book), new W44 and W45, M36/M40/M46/M48 changes, new M62/M63/M64, §3.2 (`plan_required` info) |
| DEMO.md | mail previews URL, provider recipe, new demo rows (§19.4), the support policy for blind competitions |

---

## 22. Open points for the client (do not block the build)

| # | Question | Default we ship |
|---|---|---|
| 1 | During live, may the issuer see **which invitees joined**? (D-R1-02) | Yes (joins visible; offers anonymous) |
| 2 | Should forward auctions be available to every subscriber, or stay enabled per organisation after a check? (D-R1-13; regulatory guardrail) | Per organisation, enabled by ops on request |
| 3 | Sponsored pass price | Setting default (200 SAR excl. VAT), admin-editable |
| 4 | Sales inbox for enterprise leads, and the response SLA in the success message | Empty setting; "two business days" (draft) |
| 5 | Sending domain and provider for e-mail (SPF/DKIM on a client-owned domain) | Brevo on port 2525 with a verified sender |
| 6 | Should the «قد تطرأ تعديلات…» sentence also go into the legal «قواعد المنافسات» document (a new version requires re-acceptance at join)? | Rules summary, join dialog and e-mail only |
| 7 | An official data agreement with HRDF (Forsah) or Monsha'at (Jadeer)? | None; CSV/XLSX import |
| 8 | The AI assistant for enterprise RFQs | Later phase (CONTRACT-GAP §11.2) |
