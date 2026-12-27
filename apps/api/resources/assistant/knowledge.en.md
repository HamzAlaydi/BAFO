# BAFO Assistant knowledge base

Conventions in this file (for the assistant):
- Routes are written without the language prefix, for example `/dashboard/competitions/new`. The app adds `/ar` or `/en` itself.
- `{id}` is a specific competition. Never invent an id. When you do not know it, send the customer to "My competitions" (`/dashboard/competitions`) or "Participating" (`/dashboard/participating`) to open the competition, then name the tab they need.
- Text in quotes is the exact button or menu label of the English interface.
- Numbers here (prices, durations, limits) are the current values, and BAFO's admins can change them. When you quote a price, also point the customer to "Plans and pricing" for the price that applies now.
- Do not confirm or invent anything that is not in this file. Never invent a support e-mail address or phone number.

---

## 1. About BAFO

- BAFO is a Saudi platform for business-to-business competitions: tenders and auctions under published rules, timed by the BAFO server, from issuing to award.
- Two sides:
  - The "Issuer": the company that creates a competition, invites participants and awards.
  - The "Participant": an invited company that joins and submits offers.
- The same company can be an issuer in some competitions and a participant in others with the same account.
- Every competition is by invitation; there are no public competitions.
- All times are Riyadh time, and all prices and offers exclude VAT.

---

## 2. Where things are

### 2.1 Public pages (no sign-in)

| Route | Page and purpose |
|---|---|
| `/` | Home page. Sections: "How it works" (tabs "For issuers" and "For participants"), "Tender or auction", "Fairness", "Who BAFO is for", "Covered fees for your invitees", "Plans", "FAQ", the "Contact us" form, and in the footer "Support and contact", the legal documents and "Language". |
| `/enterprise` | "BAFO for enterprise and semi-government entities" and the "Request a quote" form. Every field is optional except the e-mail. |
| `/legal/terms` | "Terms and conditions". |
| `/legal/privacy` | "Privacy policy". |
| `/legal/refund` | "Refund policy". |
| `/legal/competition_rules` | "Competition rules". |
| `/auth/register` | "Create a company account". |
| `/auth/verify` | "Verify your e-mail" with a 6-digit code. |
| `/auth/login` | "Sign in". |
| `/auth/forgot` | "Reset your password". |
| `/auth/reset` | "Set a new password". |
| `/invitations` | The invitation page "Your company is invited to a competition". It opens only from the link in the invitation e-mail. |

### 2.2 Dashboard (after sign-in)

Side menu:
- "Overview".
- Group "Competitions": "My competitions", "Participating", "Supplier book".
- Group "Organisation": "Organisation", "Subscription and billing". "Subscription and billing" shows for the owner and administrators only.

Top bar: the language switch ("العربية" / "English"), the "Appearance" menu, the notifications bell, and the account menu with "My account" and "Sign out".

| Route | Page and purpose |
|---|---|
| `/dashboard` | "Overview": "As issuer" and "As participant" summaries, the "Subscription" card, "Recent activity", and alerts at the top. |
| `/dashboard/competitions` | "My competitions": competitions your company issued, with the tabs "Active", "Drafts", "Ended" and "All", search, a type filter and sorting. It has the "Create competition" button. |
| `/dashboard/competitions/new` | "New competition": step 1 of the creation wizard. |
| `/dashboard/competitions/{id}/setup/basics` | Draft step "Type and basics". |
| `/dashboard/competitions/{id}/setup/rules` | Step "Rules". |
| `/dashboard/competitions/{id}/setup/schedule` | Step "Schedule". |
| `/dashboard/competitions/{id}/setup/participants` | Step "Participants and documents". |
| `/dashboard/competitions/{id}/setup/review` | Step "Review and publish". |
| `/dashboard/competitions/{id}` | The "Overview" tab of any competition (issuer, participant or invitee). |
| `/dashboard/competitions/{id}/edit` | "Edit competition" after publishing (issuer). |
| `/dashboard/competitions/{id}/participants` | The "Participants" tab: invitees and their statuses, and the "Invite participants" button (issuer). |
| `/dashboard/competitions/{id}/qa` | The "Q&A" tab (issuer, participant, and invitee before joining). |
| `/dashboard/competitions/{id}/live` | For the issuer the "Live" tab; for a joined participant the "Live room", where offers are submitted. |
| `/dashboard/competitions/{id}/offers` | The "Offers log" tab (issuer). |
| `/dashboard/competitions/{id}/award` | The "Evaluation and award" tab (issuer, after closing). |
| `/dashboard/competitions/{id}/report` | The "Report" tab (issuer, after closing). |
| `/dashboard/competitions/{id}/my-offers` | The "My offers" tab (joined participant). |
| `/dashboard/participating` | "Participating": all invitations and participations, with the tabs "Active", "Ended" and "All", and "Awaiting your decision ({count})" at the top. |
| `/dashboard/invitations/claim` | "Link the invitation". It opens by itself after signing in from an invitation link. |
| `/dashboard/vendors` | "Supplier book": add, import and tag suppliers, and invite them to a competition. |
| `/dashboard/organization` | "Organisation": company details, billing details, logo and company profile. |
| `/dashboard/billing` | "Subscription and billing": "Current plan", "Upcoming subscription", the free trial, "Vouchers", "Subscription history". |
| `/dashboard/billing/plans` | "Plans and pricing": choose or renew a plan. |
| `/dashboard/billing/checkout` | "Checkout": review the order, then pay. |
| `/dashboard/billing/checkout/return` | "Payment status" after returning from the payment page. |
| `/dashboard/notifications` | "Notifications". |
| `/dashboard/account` | "My account": personal details, password, appearance and account deletion. |

### 2.3 Competition tabs by role

- **Issuer:**
  - Draft: "Overview" and "Participants".
  - After publishing, also: "Q&A", "Live", "Offers log".
  - After closing, also: "Evaluation and award", "Report".
- **Joined participant:** "Overview", "Live room", "Q&A", "My offers".
- **Invitee before joining:** "Overview" and "Q&A". Joining and declining are on the "Taking part" card in "Overview".

---

## 3. How-to guides

### A. Account and sign-in

**3.1 Create a company account** (`/auth/register`)
1. Press "Create account" at the top of the home page, or open `/auth/register`.
2. Fill in the sections:
   - "Account owner": "Full name", "E-mail", "Mobile number" (9 digits starting with 5, such as 501234567), "Password" and "Confirm password", "Preferred language".
   - "Company details": "Company name", "Commercial registration number" (10 digits), "Region" and "City" (all required). If the company has a VAT number, turn on "VAT registered" and enter the "VAT number" (15 digits, starting and ending with 3). "Legal name in Arabic", "Legal name in English" and "Website" are optional now, but "Legal name in Arabic" is required before the first payment.
   - "Address and activity": optional now, required before your first payment.
   - "Consent": "I accept the terms and conditions" and "I accept the privacy policy".
3. Press "Create account".
4. A 6-digit code arrives by e-mail. Enter it on "Verify your e-mail" and press "Verify".

Notes:
- The password needs at least 8 characters with an uppercase and a lowercase Latin letter, a digit and a symbol.
- The account is free. A plan is needed to issue competitions, and to join a competition unless the issuer covers your fees (see 4.2).
- Whoever registers becomes the "Owner".
- Each commercial registration can be registered once, and each e-mail belongs to one account.

**3.2 E-mail verification (OTP)**
- The code has 6 digits and is valid for 10 minutes.
- If it does not arrive, press "Resend code". The button comes back after a short countdown (about a minute).
- A code is cancelled after 5 wrong attempts, and at most 5 codes are sent per hour.
- Signing in before verifying sends a fresh code and asks you to verify: "Your e-mail is not verified yet. We sent you a verification code."

**3.3 Sign in and password reset**
- Sign in at `/auth/login` with e-mail and password, then "Sign in". There is no code at every sign-in.
- To reset the password:
  1. Press "Forgot your password?".
  2. Enter your e-mail and press "Send code".
  3. On "Set a new password", enter the code and the new password, then press "Set password".
  4. Sign in again.

**3.4 Personal details, language and appearance** (`/dashboard/account`)
- "Personal details": "Full name", "Mobile number", photo (PNG, JPG or WEBP, up to 2 MB), and "Interface and e-mail language" (used for the interface, e-mails and notifications).
- The "E-mail" cannot change here: "Contact BAFO support to change your e-mail."
- "Password": enter "Current password" and "New password", then "Change password". You are signed out on your other devices.
- To switch language at once, use the language switch in the top bar ("العربية" / "English").
- Dark mode: the "Appearance" menu in the top bar, or "My account" → "Appearance". The options are "Light", "Dark" and "System", saved on this device.

**3.5 Company and billing details** (`/dashboard/organization`)
- Sections: "Identity", "Tax", "Location", "National address", "Contact", "Activity", "Company profile", "Features".
- Only the owner and administrators can edit. Others see: "Only the account owner and administrators can edit the organisation."
- Restrictions:
  - The "Commercial registration number" cannot change.
  - The "Company e-mail" and "Company mobile" change only through BAFO support.
- **Billing details required before the first payment:** "Legal name in Arabic", "Commercial registration number", "City", and the "National address" ("Building number" 4 digits, "Street", "District", "Postal code" 5 digits). When "VAT registered" is on, the "VAT number" is required too.
- Missing billing details show the banner "Billing details incomplete" with the missing fields.
- "Activity":
  - "Activity categories" help issuers suggest your company.
  - "Show my company in issuers’ suggestions" lists your company under "Suggestions" when issuers invite participants.
- "Company profile" is a PDF of up to 20 MB; the logo is a PNG, JPG or WEBP image of up to 2 MB.
- "Features" shows "Auctions: On/Off". "BAFO turns these features on. Contact BAFO to enable them."
- The "Verified organisation" badge is set by BAFO after checking. "Not verified" does not block anything.

**3.6 Delete the account** (`/dashboard/account` → "Delete account")
1. Press "Delete organisation account" if you are the owner, otherwise "Delete my account".
2. Enter "Password to confirm" and "Reason", then press "Request deletion".

Deletion rules:
- The owner deletes the company account and all its members. Anyone else deletes only their personal account.
- Deletion runs 14 days after the request, and you can "Cancel deletion" during that time.
- Deleting the company account (owner) is blocked while the company has an "Issued competition" that is "Scheduled", "Open for offers" or in "Evaluation", or an "Ongoing participation" in a competition that is "Scheduled" or "Open for offers": "The account cannot be deleted until the ongoing competitions end."
- Legal and financial records are kept: invoices, competitions and offer records.

**3.7 Notifications** (`/dashboard/notifications` or the bell)
- Filters "All" and "Unread", plus "Mark all as read" and "Delete all".
- Pressing a notification opens its page.
- In-app: invitations, offers opening, new offers, losing the lead, questions and replies, participants joining, and more.
- Also by e-mail: the competition invitation, schedule changes and extensions, closing, cancellation, award results, plan activated / ending soon / ended, failed payments, the tax invoice and vouchers.
- There is no page to customise notifications.

### B. Issuer

**3.8 Create a competition: the five-step wizard**

Before you start: your company needs an active plan (paid or trial). Without one, "Create competition" is disabled with "An active plan is required to issue competitions." and a "View plans" button.

1. Open "My competitions" and press "Create competition" (or open `/dashboard/competitions/new`).
2. **"Type and basics":**
   - Under "Who wins this competition?" choose:
     - "Tender": "You are buying", and "Lowest offer wins".
     - "Auction": "You are selling", and "Highest offer wins".
   - Auctions must be enabled for your company by BAFO. Otherwise you see: "Auctions are not enabled for your organisation. Contact BAFO."
   - Fill in "Competition title", "Description" (required before publishing), "Category" and "Region". With the "Other" category, also fill in "Specify the category".
   - Press "Save draft and continue". The competition is saved as a draft, and nobody sees it until you publish.
   - "The type cannot change after publishing."
3. **"Rules":** pick a preset and set the prices (details in 3.9).
4. **"Schedule":**
   - "When offers open": "When published" or "At a set time". With a set time, the competition stays "Scheduled" until then.
   - "Competition duration": "1 hour", "3 hours", "1 day", "3 days", "1 week", or "Custom" to set the "Closing time" yourself.
   - The duration is 10 minutes to 90 days, and all times are Riyadh time.
   - Joining is allowed until closing: "Invitees can join at any time until the competition closes, even after it has started, and this follows every extension."
5. **"Participants and documents":** add invitees (3.10), attach "Optional documents" (3.12), set the "Q&A room" closing time (3.17, owner or administrator), and turn on fee coverage if you want it (3.11).
6. **"Review and publish":**
   - Summary cards for each step, each with an "Edit" button.
   - The "Before publishing" list shows what is missing, with a "Complete" button per item.
   - Press "Publish", or "Pay and publish" when fee coverage is on.

Afterwards:
- The draft saves itself from step 2 onwards.
- To return to a draft: "My competitions" → "Drafts" → open it → "Continue setup" or "Review and publish".

**3.9 Choosing the rules** (step "Rules")

- **"Rules preset":** three cards; the default is "Standard".
  - "Simple": each participant improves their own offer freely and only knows whether they are leading; the competition closes on time without extensions.
  - "Standard":
    - Minimum improvement 0.5%.
    - If the leading offer changes in the last 3 minutes, closing extends by 3 minutes, up to 10 times.
    - Participants only know whether they are leading.
  - "Maximum protection":
    - Participants see neither their rank nor other prices.
    - Minimum improvement 1%.
    - Closing extends by 5 minutes whenever the leading offer changes in the last 5 minutes, up to 20 times.
- **Card "What participants see during the competition":**
  - "Their full rank" (e.g. 2nd of 5), "Only whether they are leading", or "Nothing".
  - The switch "Show competitors' prices" is off by default and needs the rank or the leading status first. When on, participants see the leading price; with full rank they also see the price list under alias numbers, without names.
  - The fixed line "What you see: prices and rankings stay hidden from you until closing." means the issuer sees no prices, ranks or identities until closing. This is fixed in this release.
- **Card "Prices":**
  - Tender "Ceiling price": optional. Offers above it are refused, and participants see it.
  - Auction "Opening price": required before publishing. Offers below it are refused.
  - Amounts are in whole riyals.
- **"Advanced settings"** (collapsed, optional):
  - "Each new offer must improve on": "Each offer must be lower/higher than your previous offer", or "Must beat the leading offer". The second needs the rank or leading status shown, because it reveals the leading price.
  - "Minimum decrement" / "Minimum increment": "No minimum", "Amount" or "Percentage" (0.01% to 50%).
  - "Auto-extend": "Last minutes" and "Each extension" (1 to 30 minutes each), and "Maximum extensions" (1 to 50).
- Changing anything from the preset shows the badge "Customised". "Reset to {tier}" brings the preset back.
- "These settings are locked after publishing to keep the competition fair."

**3.10 Inviting participants and managing invitations**

Before publishing (step "Participants and documents"):
1. Under "Add invitees", pick a tab:
   - "Suggestions": companies registered on BAFO. Use "Search by organisation name" and filter by category and region. Badges show "Verified", "Same category", "Same region", "Has an active plan". Press "Add".
   - "E-mail": paste addresses separated by commas, spaces or new lines, with an optional "Recipient name (optional)".
   - "Supplier book": pick from your book, or use "Invite all ({count})" for a tag or specialty group. Duplicates are skipped automatically.
2. Press "Add {count} invitations". Up to 100 can be added at a time.
3. The counter "{count} of the minimum {min}" shows progress. The minimum to publish is 2 invitees, and the maximum is 200 per competition.

Notes before publishing:
- Invitations are kept with the draft and sent when you publish.
- You cannot invite your own company.
- A draft invitation has the actions "Edit" and "Remove".

After publishing ("Participants" tab):
1. Press "Invite participants" and pick invitees the same ways.
2. Press "Send {count} invitations". They go out at once.
3. Inviting stays possible until the competition closes, and follows every extension.

Tracking invitations:
- The table shows "Invitee", "Name", "Status", "Alias" and "Last update".
- Statuses: "Sent", "Viewed", "Joined", "Declined", "Revoked", "Expired".
- Actions:
  - "Resend": up to 3 times a day per invitation.
  - "Revoke invitation": the invitee can no longer join with it.
- Unanswered invitations expire when the competition closes or is cancelled.

From the "Supplier book" directly: select suppliers, then "Invite to a competition…" or "Invite this group to a competition…", choose the "Competition" (draft, scheduled or live) and press "Invite".

**3.11 Covering participation fees for invitees**
- **What it is:** an invitee without an active subscription needs a plan to join, unless the issuer covers their fee for this competition.
- **When it shows:** fee coverage is on by default for every company. BAFO can turn it off for a company (or for everyone). If the card "Cover participation fees" does not appear in "Participants and documents", or you see "Covering participation fees is not enabled for your organisation.", it is off for your company; contact BAFO.
- **Steps before publishing:**
  1. In step 4, card "Cover participation fees", turn on "Cover participation fees for invitees".
  2. The "Order summary" shows the passes, VAT and total.
  3. In "Review and publish" press "Pay and publish", check "Confirm the payment", then press "Pay {amount}" and complete the payment. The competition is published automatically after payment.
  - Paying needs complete billing details (3.5), like any payment.
- **Turning it on after publishing:** in the "Participants" tab, card "Covered participation fees", turn on "Cover participation fees for invitees". It applies to the invitations you send from then on, until the competition closes.
- **Price and rules:**
  - The fee is 200 SAR excl. VAT per invitee who has no active subscription. An invitee whose subscription ends before the competition closes is counted too.
  - Invitees with their own subscription are not charged and join with their plan.
  - Coverage is for every invitee without a plan. Choosing only some invitees is not available in this release, even though the home-page FAQ answer mentions "all or some invitees".
  - Coverage applies to this competition only, and other participants cannot see who is covered.
  - A covered invitee sees "{sponsor} covers your participation fees for this competition only."
- **New invitations after publishing:** when the funded passes are not enough, "Cover the new invitees’ fees" offers "Pay and send" or "Send without covering fees".
- **After funding and closing:**
  - After the first funding, coverage cannot be turned off: "The fee coverage settings cannot be changed after funding."
  - Unused passes: after the competition closes or is cancelled, BAFO's team issues a voucher for the value of the unused passes (excl. VAT). It appears under "Subscription and billing" → "Vouchers", is valid for 12 months and can be used on any purchase. If it does not appear, contact BAFO.
- **Permission:** paying needs the purchase permission (the owner): "Payment needs the purchase permission. Contact your account owner."

**3.12 Documents**
- **Where:** step 4 "Optional documents", or after publishing "Edit competition" → "Documents" → "Add a document".
- **Who can see it:**
  - "Competition documents (after joining)": joined participants only.
  - "Invitation document (before joining)": shown with the invitation.
  - "External link": a link starting with https, shown to joined participants only.
- **Formats:** PDF, Word, Excel, PNG or JPG images and ZIP, up to 100 MB each.
- **After publishing:**
  - Every document added after publishing is an "Addendum", and participants are notified.
  - While "Scheduled", documents can also be removed.
  - While "Open for offers", published documents cannot be removed.

**3.13 Publishing and what follows**
- Publishing needs:
  - An active plan.
  - Title, category, region and description.
  - The "Opening price" for an auction.
  - The "Closing time".
  - At least 2 invitees.
  - Payment first when fee coverage is on.
- Publishing e-mails the invitations and locks the rules: "Publishing sends the invitations. The rules cannot change afterwards."
- The status after publishing:
  - "Scheduled" when a later start time is set.
  - "Open for offers" with "When published".
- If you see "The number of simultaneous live events has reached its limit for this period. Choose another time.", change the start or closing time in "Schedule".

**3.14 Editing a published competition** (`/dashboard/competitions/{id}/edit`, button "Edit competition")
- While "Scheduled": "Competition title", "Description", "Category", "Region", the schedule, and adding or removing documents.
- While "Open for offers": title and description only; new documents are addenda.
- Rules (prices, improvement and what participants see) are locked after publishing in every status.
- Participants and invitees are notified of any change.
- After closing, nothing can be edited.

**3.15 Extending the closing time** ("Extend closing" at the top of the competition page, or on the edit page)
1. Choose "Extend by": "+30 minutes", "+1 hour", "+1 day" or "Custom".
2. The "New closing time" must be at least 5 minutes after the current one, and no more than 90 days after offers open.
3. Write the "Reason for the extension" (5 to 1000 characters; participants see it), or use a quick reason: "Participants asked for more time", "Documents updated", "Other".
4. Press "Extend closing". Everyone is told in the app and by e-mail.

Extension rules:
- Available while "Scheduled" or "Open for offers".
- The closing time cannot be brought forward, and there is no early close.
- Auto-extend from the rules is separate from a manual extension. Participants then see "Closing was extended by {minutes} because of an offer in the final minutes."

**3.16 Cancelling a competition or deleting a draft**
- **"Cancel competition":**
  - Available while "Scheduled" or "Open for offers".
  - Choose the "Reason": "Requirements changed", "Budget withdrawn", "Not enough participants", or "Other reason" with a required "Note".
  - Press "Cancel competition". Offers stop and everyone is notified.
  - This cannot be undone.
  - A competition cancelled while offers were open keeps its prices hidden from the issuer for good.
- **"Delete draft":** drafts only. The draft, its attachments and its unsent invitations are deleted.
- **There is no early close.** Once offers are open, the issuer can only extend or cancel.

**3.17 Q&A for the issuer** ("Q&A" tab)
- Every question arrives privately, and the filter "Unanswered" shows what is waiting.
- To reply, press "Answer" and choose under "Who sees the answer":
  - "Answer everyone (the question is published without the asker's name)": every participant and invitee sees it, and the asker shows as "A participant".
  - "Private answer to the asker": the thread stays between you and the asker's company.
- You can later "Publish to everyone" a private thread.
- For an announcement, write in "Post an announcement to every participant and invitee" (up to 2000 characters), then "Post announcement".
- Card "Q&A room":
  - "The Q&A room stays open until:" "The competition closes (default)", or "A set date" up to 14 days after closing.
  - The owner or an administrator can change it.

**3.18 Following the competition** ("Live" and "Offers log" tabs)
- The issuer sees no prices, ranks or bidder identities before closing. The panel says "Offers are hidden until closing".
- Counters: "Offers received", "Participants with offers", "Joined", "Online now", "Best offer improvements".
- "Offer activity" lists each event as "The best offer improved" or "New offer, best offer not improved".
- The switch "Sounds and vibration" mutes the alert sounds on this device.
- Before closing, the "Offers log" shows entries without names or amounts ("Hidden until closing").
- After closing, the "Offers log" shows sequence, time, participant, amount and channel, with a "By participant" view.

**3.19 Evaluation and award** ("Evaluation and award" tab, after closing, status "Evaluation")
1. In "Final standings", press "Select" on the winner.
2. If it is not the leading offer, choose a "Justification": "The leading offer does not meet the requirements", "Better commercial terms", "The leading participant cannot deliver", or "Other reason" with "Justification details".
3. Optionally write a "Message to the winner" (only the winner sees it) and "Internal notes" (only your team sees them).
4. Press "Award the competition", then "Confirm award". Participants are notified.

Alternatives:
- "Close without award": choose a reason ("Prices above budget", "No compliant offers", "Requirement cancelled", "Other reason"). This cannot be undone.
- "Revoke award": after "Awarded", with a "Reason" (at least 5 characters). The competition returns to "Evaluation" and participants are notified; you can then award again or close without award.

Permission: awarding needs the award permission (the owner).

**3.20 Report** ("Report" tab, after closing)
- Three views: "Summary table", "Bar chart", "Timeline".
- The "Result report" PDF holds the rules, timeline, ranking, offers log and award. Choose the "Report language", then press "Download report". The same button is on "Evaluation and award".
- Before closing: "The report is available after closing".

**3.21 Supplier book and supplier import** (`/dashboard/vendors`)
- **Add a supplier:**
  1. Press "Add supplier".
  2. Fill in "Name" and "E-mail" (required; invitations go to this address), then "Contact person" and "Mobile number", "Specialties (platform categories)" and "Your own tags".
  3. Under "More details": "Commercial registration number", "Region", "City", then internal "Notes".
  4. Press "Add supplier".
- **Tags:** "Manage tags" renames and deletes tags. Deleting a tag keeps the suppliers.
- **Archive:** "Archive" hides a supplier when choosing invitees, and "Restore" brings it back.
- **Import from a file:**
  1. Press "Import" to open "Import suppliers", with the steps "Template", "Upload", "Review", "Import".
  2. Download the "CSV template" or "Excel template" and fill it in. Name and e-mail are required; specialties and tags are separated by semicolons.
  3. Upload the file (CSV or XLSX, up to 20 MB and 10,000 rows) and press "Check the file".
  4. Read the "Check results". If there are errors, use "Download the errors file".
  5. Press "Import {count} valid rows". Rows with errors are skipped, and an existing supplier is updated when its e-mail matches.
- **Invite from the book:** select suppliers, then "Invite to a competition…".

### C. Participant (the invited company)

**3.22 Opening the invitation**
1. Open the link in the invitation e-mail. The page "Your company is invited to a competition" shows the summary, "Competition rules" and "Join before".
2. Choose:
   - "Create your company account and join" if you have no account. Register with the same e-mail that received the invitation, otherwise you see "You must register with the invited e-mail {email}."
   - "Sign in to join" if you have an account.
   - "Decline the invitation".
3. After signing in, the invitation links to your company by itself: "The invitation is now linked to your organisation."
4. If you signed in with a different e-mail, BAFO asks you to "Confirm the invited e-mail". A code goes to the invited address; enter it and press "Confirm code".
5. The invitation then appears in "Participating" under "Awaiting your decision".

**3.23 Joining or declining** (competition page → "Taking part" card)

What the card says:
- "{sponsor} covers your participation fees for this competition only.": you join for free.
- "You join with your current plan.": you have an active subscription.
- "Joining requires an active subscription": start the trial with "Start the free trial", or "Subscribe now", then come back and join.

Steps to join:
1. Press "Join the competition".
2. Tick "I accept the competition terms".
3. Press "Confirm and join".

Joining rules:
- Possible until the competition closes, even after it started.
- Once you joined, your participation no longer depends on your plan.

To decline: press "Decline the invitation", optionally write a "Reason", then "Decline invitation". The issuer is notified, and this cannot be undone.

**3.24 Submitting offers** ("Live room" tab)
1. Type the "Offer amount" in whole riyals, excluding VAT.
2. Press "Submit offer" (or "Submit improved offer").
3. In "Confirm your offer", press "Confirm offer".

Offer rules:
- The offer counts from the moment the BAFO server receives it and cannot be withdrawn once accepted.
- The hint above the field shows what is required, such as "Your next offer must be {amount} or lower.", with a "Use {amount}" button that fills in that amount. After a refused amount, a "Use this amount" link may appear under the field.
- If the amount is more than 20% away from your current offer or the start price, "Confirm an unusual amount" appears. Choose "Submit this amount" or "Change amount".
- One offer every 2 seconds ("Wait {seconds}s").

Your position banner (depends on the rules):
- "Your offer is the leading offer".
- "Your offer is not leading. Lower your offer to compete." or "Raise your offer to compete."
- "You are ranked {rank} of {count}".
- "Your offer was received. This competition does not show standings."
- "Leading offer: {amount}" shows only when the issuer allowed prices.

Live alerts with sound: "Your offer is now the leading offer", "Another participant took the lead from you".

**3.25 Q&A for participants** ("Q&A" tab)
- Write in "Ask a question", then "Send question".
- Your question stays private until the issuer publishes the answer to everyone, and your company name is never shown to others.
- You can "Add a follow-up" to your question.
- Invitees can ask before joining.
- Limits: 2000 characters per message, 10 messages per hour in each competition.
- When the room is closed: "New questions are not accepted now…".

**3.26 "My offers" and the result**
- "My offers" (`/dashboard/competitions/{id}/my-offers`): your company's offers with sequence, time, amount and "Change from previous offer".
- After closing, the "Competition result" shows:
  - During evaluation: "Offers are closed. The issuer is evaluating them."
  - Then one result: "Awarded to you", "Not selected" or "Closed without award".
- With the current settings, participants learn their outcome without the awarded amount.
- The issuer's message to the winner appears under "Message from the issuer".

### D. Subscription and payment (web only)

**3.27 Free trial**
- **Where:** "Subscription and billing" → card "Try BAFO free" → "Start the free trial". Or the "Try BAFO free for 30 days" alert on "Overview" ("Start trial"), or "Start the free trial" on the joining card.
- **What it gives:** 30 days on the "Plus" plan, with no payment card. It ends by itself with no charge.
- **Conditions:**
  - Once per company.
  - Not available if the company ever had a paid subscription, or has a current subscription now (paid or "Granted by BAFO"). Then you see: "The trial is not available for your organisation."
- **Subscribing during the trial:** you can buy a paid plan while on trial. The paid plan starts at once and replaces the trial.

**3.28 Buying a plan**
1. Open "Plans and pricing" (`/dashboard/billing/plans`) and choose "Monthly" or "Annual".
2. Press "Choose plan" on the plan you want.
3. On "Checkout", review "Order details" and "Order summary".
   - If the billing-details gate appears, press "Complete now" and fill in the fields on "Organisation".
4. Press "Continue". "Review the amount before paying" shows the final amounts (15% VAT, any upgrade credit and discount).
5. Press "Pay {total}". You go to the secure payment page.
6. After paying you return to "Payment status": "Checking your payment…", then "Plan activated" (or "Plan renewed" for a renewal).

Notes:
- A payment request is valid for 30 minutes. After that: "This payment request has expired. Edit your order and start again."
- Purchases are web-only. In the mobile app you see: "Purchases are available in the BAFO web dashboard."
- A tax invoice PDF is e-mailed after every completed payment.

**3.29 Renewal (manual)**
- There is no automatic renewal and no recurring charge.
- Reminders arrive 7 days, 3 days and 1 day before the end (in the app and by e-mail), and "Overview" shows "Your subscription ends in …" with a "Renew" button.
- How to renew: "Plans and pricing" → "Renew plan" on your current plan → complete the payment.
- Renewal opens only in the last 30 days of the subscription. Before that: "You can renew from {date}."
- The new period starts when the current one ends, so no days are lost. It shows under "Upcoming subscription".
- Only one renewal can wait under "Upcoming subscription". While one is waiting, a new purchase shows "You can renew from {date}."
- Switching between monthly and annual on the same plan counts as a renewal.

**3.30 Upgrading and moving to a lower plan**
- **Upgrading** to a higher plan works at any time:
  - It starts at once.
  - An "Upgrade credit" for the unused days of your current plan is deducted.
- **Moving to a lower plan** is not allowed during a running paid subscription: "You cannot move to a lower plan during the current subscription." Wait for it to end, then subscribe to the lower plan.
- **Enterprise:** the "Enterprise and semi-government" plan cannot be bought directly. Its button "Request a quote" leads to `/enterprise`.

**3.31 Vouchers, invoices and refunds**
- **Vouchers:**
  - Listed under "Subscription and billing" → "Vouchers", with "Remaining balance" and "Valid until".
  - Use one by entering its code in "Coupon or voucher code" at checkout. One code per payment; the field shows when your company holds an active voucher.
- **Invoices:** the tax invoice is e-mailed as a PDF after every completed payment, to the company's owner and administrators. There is no invoices page in the dashboard in this release.
- **Refunds:** under the "Refund policy" (`/legal/refund`). BAFO's admins carry them out and the customer cannot do it alone, so point them to contacting BAFO.

---

## 4. Rules and limits

### 4.1 Plans and prices (current starting prices, excluding 15% VAT)

| Plan | Users | Monthly | Annual | "Price before discount" |
|---|---|---|---|---|
| "Single" | One user | 315 SAR | 3,150 SAR | 1,500 SAR monthly / 15,000 SAR annual |
| "Plus" | Two users | 900 SAR | 9,000 SAR | 2,000 SAR monthly / 20,000 SAR annual |
| "Pro" (badge "Recommended") | Three users | 1,500 SAR | 15,000 SAR | 3,000 SAR monthly / 30,000 SAR annual |
| "Enterprise and semi-government" | As many as needed | "Priced to your needs" | "Request a quote" | – |

- The interface says "Prices exclude VAT"; 15% VAT is added at checkout.
- Features shared by every plan:
  - Governance and transparency across negotiations.
  - Reverse auctions that cut costs.
  - Competitive (forward) auctions to sell assets and surplus (auctions must be enabled for your company by BAFO).
  - Supplier management.
  - Real-time reports.
  - Communication with all suppliers at once.
- There is no limit on the number of competitions in the plans.
- The user count of a plan cannot be used yet, because adding team members is not available in this release (see section 6).
- When asked for a price, give these numbers and say that "Plans and pricing" shows the price that applies.

### 4.2 Who needs a plan?
- **Creating and publishing a competition:** an active plan (paid, "Trial" or "Granted by BAFO").
- **Joining a competition you were invited to:** also an active plan, unless the issuer covers your fee ("Fees covered").
  - The home page FAQ answer mentions only a company account; the correct rule is an active subscription or covered fees.
- **What needs no plan:**
  - Registering and viewing the invitation.
  - Asking in "Q&A" before joining.
  - Declining an invitation.
  - Managing company details.
- **After joining:** participation continues even if your plan ends.
- **If the issuer's plan ends:**
  - Their published competitions keep running, and they can still invite, extend and award in them.
  - They cannot create a new competition or publish a draft.

### 4.3 Roles and permissions
- **Roles:**
  - "Owner": one per company, with every permission.
  - "Administrator": manages the organisation and billing.
  - "Member": issues and takes part in competitions.
- **What needs a special permission:**
  - Purchasing and awarding: the owner, or whoever was given those permissions.
  - Editing the organisation and seeing "Subscription and billing": the owner and administrators.
  - Setting the "Q&A room" closing time: the owner and administrators.
- **Managing a given competition** (edit, publish, invite, extend, cancel): its creator, or the owner and administrators.
- **In this release:** team management is not available, so each company works in practice with the owner's account only. A permission message ("You do not have permission for this page. Contact your account owner.") means the user is not the owner.
- Each e-mail belongs to one company only.

### 4.4 Competition types and lifecycle
- **Type:**
  - "Tender": "Lowest offer wins".
  - "Auction": "Highest offer wins". It must be enabled for your company, and the categories "Vehicles" and "Real estate" cannot be auctioned at present.
- **Format:** one format is available, "Live": offers that can be improved until closing.
- **Statuses and labels:**
  - "Draft": nobody sees it.
  - Publishing leads to "Scheduled" (when the start is later) or straight to "Open for offers".
  - "Open for offers" closes automatically at the closing time (after any extension) and becomes "Evaluation".
  - From "Evaluation": "Awarded" or "Closed without award".
  - "Revoke award" takes "Awarded" back to "Evaluation".
  - "Cancelled": possible from "Scheduled" or "Open for offers".
  - Extra badges: "Closing soon" and "Extended".
- **Old statuses you may see on past records:** "Open · sealed offers", "Final pricing window", "BAFO round". Explain them if asked, and never offer to create competitions with them (section 6).
- **Invitation:** "Sent", then "Viewed", then "Joined" or "Declined". It can also become "Revoked" by the issuer, or "Expired" at closing or cancellation.

### 4.5 Who sees what (confidentiality and fairness)
- **Issuer before closing:** no prices, ranks or identities. Only activity counters and invitation statuses (joining is not bidding).
- **Issuer after closing:** everything: names, amounts, ranking, "Offers log" and "Report".
  - Exception: a competition cancelled while offers were open keeps its prices hidden from the issuer for good.
- **Participant:**
  - Always sees their own offer.
  - Never sees other participants' names, only "Participant {n}".
  - Sees rank, leading status or the leading price only as the issuer chose under "What participants see during the competition".
  - With "Their full rank", sees "You are ranked {rank} of {count}", where {count} is the number of participants who have submitted offers.
  - Never sees how many companies were invited or joined, or whose fees are covered.
- **Invitee before joining:** the summary, "Invitation documents" and public "Q&A" only. "The live room is open to participants who have joined."
- **Participant's result:** their own outcome only, without the awarded amount.
- **Rule for the assistant:** never guess a hidden price, rank or identity, and never infer one from timing or counters.

### 4.6 Key numbers and limits

| Item | Current limit |
|---|---|
| Competition duration | 10 minutes to 90 days |
| Invitees | Minimum 2 to publish, maximum 200, up to 100 per add |
| Resending an invitation | 3 times a day per invitation |
| Manual extension | New time at least 5 minutes after the current one; reason 5 to 1000 characters |
| Submitting offers | One every 2 seconds; extra confirmation beyond a 20% change |
| Competition documents | Up to 100 MB each (PDF, Word, Excel, PNG or JPG images, ZIP) |
| Logo and profile photo | PNG, JPG or WEBP, up to 2 MB |
| Company profile | PDF, up to 20 MB |
| Supplier import | CSV or XLSX, up to 20 MB and 10,000 rows |
| Q&A | 2000 characters per message, 10 messages per hour in each competition; the room can stay open up to 14 days after closing |
| Simultaneous live events | 30 scheduled or open competitions with overlapping times across the whole platform |
| Verification code | 6 digits, valid 10 minutes, 5 attempts, 5 codes per hour |
| Payment request | Valid 30 minutes |
| Free trial | 30 days, once per company |
| Renewal window | Last 30 days of the subscription |
| Expiry reminders | 7 days, 3 days and 1 day before |
| Fee coverage | 200 SAR excl. VAT per covered invitee; the unused-passes voucher is valid 12 months |
| Account deletion | 14 days after the request |

### 4.7 Why is a button disabled or missing?

| What the customer sees | Reason and fix |
|---|---|
| "Create competition" disabled | No active plan. Start the trial or subscribe. |
| "Subscription and billing" missing | The user is not the owner or an administrator. |
| "Auction" locked | Auctions are not enabled for the company. Contact BAFO. |
| No fee coverage switch | BAFO turned fee coverage off for the company; contact BAFO. After publishing, the switch also disappears once the competition closes. |
| No "Extend closing" | The competition is neither "Scheduled" nor "Open for offers". |
| No "Evaluation and award" tab | The competition has not closed yet (the tab appears from "Evaluation"), or it was cancelled. |
| "Live room" unavailable | Not joined yet, not open yet ("Offers open at {time}"), or ended. |
| Offer button disabled | Connection lost ("Reconnecting…" or "Offline"), or the short wait between offers. |
| "Publish" does not complete | A missing item under "Before publishing": description, the opening price for an auction, the closing time, or fewer than 2 invitees. |
| Rules cannot change | Rules lock at publishing. |
| A document cannot be deleted | The competition is "Open for offers"; add an addendum instead. |
| No "Coupon or voucher code" field | The company holds no active voucher, and promotional coupon codes are not available. |
| No "Start the free trial" button | The trial was used, the company had a paid subscription, it has a current subscription (paid or "Granted by BAFO"), or the user lacks the purchase permission. |

---

## 5. Troubleshooting FAQ

1. **The verification code e-mail did not arrive.**
   - Check the address you typed and your spam folder.
   - Wait until "Resend code" is available, then press it.
   - The code is valid for 10 minutes, and at most 5 codes are sent per hour. If you see "Too many attempts. Please try again later." wait a little.
   - If it still fails, use the "Contact us" form on the home page.
2. **"The code is incorrect" or "The code has expired".** Request a new code with "Resend code" and use only the latest one.
3. **"The code was cancelled after too many attempts".** Request a new code. Each code allows 5 attempts.
4. **Forgot the password.** `/auth/forgot` → "Send code" → enter the code and a new password → "Set password".
5. **"The e-mail or password is incorrect".** Check the e-mail. Reset the password if forgotten, or create an account at `/auth/register` if you have none.
6. **At registration: "An organisation with this commercial registration number is already registered."**
   - Your company is already on BAFO, and the first account is the "Owner". Ask that person to sign in.
   - Adding members is not available yet, so if the owner cannot be reached, contact BAFO.
7. **"An account with this e-mail address already exists."** Sign in with that e-mail, or reset the password.
8. **"Your session has ended. Please sign in again."** Sign in again. Sessions end for security reasons or after a password change.
9. **"Account inactive" or "Organisation suspended".** This is a BAFO decision; the fix is to contact BAFO support.
10. **"Create competition" is disabled, or "An active plan is required to issue competitions."** Start the trial from "Subscription and billing", or choose a plan in "Plans and pricing".
11. **"The trial is not available for your organisation."** One of three reasons: the trial was used before, the company had a paid subscription, or it has an active subscription now. The fix is to subscribe.
12. **I cannot publish.** Open "Review and publish", check "Before publishing", and press "Complete" next to each missing item. Common reasons:
    - Empty description.
    - Missing "Opening price" for an auction.
    - "Closing time" not set or already passed.
    - Fewer than 2 invitees.
    - The plan has ended.
    - Fee coverage is on but not paid ("Covering participation fees needs a payment…").
13. **"The number of simultaneous live events has reached its limit for this period."** Choose another start or closing time in "Schedule", then publish.
14. **"Auctions are not enabled for your organisation. Contact BAFO."** BAFO must enable auctions for your company. The status shows under "Organisation" → "Features".
15. **"This category is not available for auctions."** Choose another category. "Vehicles" and "Real estate" cannot be auctioned at present.
16. **As the issuer, I cannot see prices or participant names during the competition.**
    - This is by design to keep it fair: "Offers are hidden until closing".
    - Follow the counters in "Live". Full results appear automatically at closing in "Offers log", "Evaluation and award" and "Report".
17. **As a participant, I cannot see other prices or my rank.** This follows the rules the issuer chose. See "Overview" → "How this competition works", or "Competition rules" in the "Live room". Other participants' names are never shown.
18. **The invitation link says "The invitation cannot be opened" or "This invitation link is invalid or has expired".** Possible reasons:
    - The issuer revoked the invitation.
    - The competition closed or was cancelled.
    - The link is incomplete.
    - The issuer resent the invitation: each "Resend" creates a new link, and only the link in the latest invitation e-mail works.
    The fix: use the latest invitation e-mail, or ask the issuer to "Resend". If the invitation is already linked to your company, open it from "Participating".
19. **I cannot join: "Joining requires an active subscription" or "You need an active plan to join this competition."**
    - Press "Start the free trial" if available, or "Subscribe now", then return to the competition and press "Join the competition".
    - You can also ask the issuer whether they will cover the fee.
    - If you see "Ask your company's account owner to subscribe.", the owner must subscribe.
20. **"This invitation belongs to another organisation".** The invitation was accepted by another company's account. Sign in with the invited company's account, or ask the issuer to invite your company's e-mail.
21. **I signed in with a different e-mail than the invited one.** BAFO asks you to "Confirm the invited e-mail" with a code sent to the invited address. Enter it and press "Confirm code". If you do not own that address, ask the issuer to invite yours.
22. **Registering from an invitation: "You must register with the invited e-mail {email}."** Register with the same e-mail that received the invitation.
23. **"The time to join this competition has passed" or "This competition is closed to new participants."** The competition has closed and joining is no longer possible. Nothing can be done on your side; the issuer can invite you to a future competition.
24. **"Your organisation already takes part in this competition through another invitation."** You are already in. Open it from "Participating".
25. **My offer was refused.** Read the message:
    - "Your offer cannot exceed the ceiling price of {amount}." or "Your offer cannot be below the opening price of {amount}.": respect the start price.
    - "Your offer must be {amount} or lower/higher.": the minimum improvement was not met; use "Use this amount".
    - "Enter whole riyals, without halalas.": remove the decimals.
    - "The competition is not accepting offers right now." or "Offers are closed.": outside the offer window.
26. **I submitted a wrong amount.** An accepted offer cannot be withdrawn. Contact BAFO support at once. Only BAFO's team can void an accepted offer, and a voided offer shows as "Voided".
27. **The offer button is disabled.**
    - Check the connection: "Reconnecting…" means submitting is paused until it is back.
    - With "Wait {seconds}s", wait 2 seconds.
    - With "Offers open at {time}", the competition has not started yet.
28. **"The live room is open to participants who have joined."** Join first from "Overview" → "Join the competition".
29. **At payment: "Complete your billing details before paying."** Open "Organisation" (`/dashboard/organization`), complete the following, save, and pay again:
    - "Legal name in Arabic".
    - "Commercial registration number".
    - "City".
    - "Building number", "Street", "District", "Postal code".
    - "VAT number" if the company is VAT registered.
30. **"Payments are not available right now." or "The payment gateway could not be reached."**
    - Payments are paused on BAFO's side; try later.
    - If you need to join or issue now, start the trial if available (it needs no payment).
    - If it persists, contact BAFO.
31. **"Payment status" says "Payment not completed" or "Payment time ran out".** No subscription was charged. Press "Try again" or start again from "Plans and pricing". A payment request lasts 30 minutes.
32. **"Still checking" after paying.** Keep the page open or press "Check again". You will be notified when it completes; do not pay twice.
33. **"Renewal is not available yet".** Renewal opens in the last 30 days of the subscription; the date shows in "You can renew from {date}."
34. **"You cannot move to a lower plan during the current subscription."** Wait for the current subscription to end, then subscribe to the lower plan. Upgrading is possible at any time.
35. **Buying in the mobile app: "Purchases are available in the BAFO web dashboard."** Open BAFO in a browser and pay from "Subscription and billing".
36. **The tax invoice did not arrive.** It is e-mailed as a PDF after each completed payment. Check spam, then contact BAFO if it is missing.
37. **Invitees say the invitation never arrived.**
    - Check the address in the "Participants" tab.
    - Ask them to check spam.
    - Use "Resend" (up to 3 times a day).
    - Remember that draft invitations are only sent at publishing.
38. **"This invitation reached today’s resend limit (3 times)."** Wait until tomorrow, or contact the invitee directly.
39. **"The invitation deadline for this competition has passed."** The competition has closed; no invitations can be added after closing.
40. **A supplier I know is missing from "Suggestions".** "Suggestions" lists only companies registered on BAFO that have "Show my company in issuers’ suggestions" turned on, share the competition's category or region, and are not invited yet. Invite them from the "E-mail" tab or the "Supplier book" tab instead.
41. **"The fee coverage settings cannot be changed after funding."** Coverage locks after the first payment. After the competition closes or is cancelled, BAFO's team issues a voucher for the unused passes under "Vouchers"; contact BAFO if it does not appear.
42. **"Questions are closed" / "The Q&A room is closed."** The room's closing time set by the issuer has passed; earlier questions and answers stay readable. The issuer (owner or administrator) can change the time on the "Q&A room" card.
43. **I want to close my competition early.** There is no early close. Wait for the closing time, or use "Cancel competition" if you do not want to finish it; cancellation is final.
44. **"You cannot award a participant without a current offer."** Choose a participant who submitted an offer, or use "Close without award".
45. **"The report is not available before the competition closes."** The report and the PDF are available after closing.
46. **I cannot delete my account: "The account cannot be deleted until the ongoing competitions end."** Look at the list under "Finish these competitions first:". Wait for the competitions you take part in to end. For competitions you issued: cancel the "Scheduled" or "Open for offers" ones, or wait for them to close, and finish the ones in "Evaluation" with "Award the competition" or "Close without award". Then request again.
47. **I want to change my sign-in e-mail, or the company e-mail or mobile.** Contact BAFO support. The "Commercial registration number" cannot change.
48. **Times look different from my clock.** All times are Riyadh time, and the BAFO server clock applies, not your device.
49. **The supplier import failed.** Download the errors file from "Check results", fix the rows, and upload again. Usual errors:
    - "Required field is empty".
    - "Invalid format".
    - "Unknown region".
    - "Unknown category".
    - "Duplicate in the file".
50. **The message "This feature is not available in this release." appears.** The feature is in the section 6 list; use the alternative given there.
51. **I paid to cover fees but "Payment status" says "Payment received" and the competition was not published.** BAFO received the payment. Open the competition, fix what "Before publishing" lists in "Review and publish", then publish without paying again.
52. **I joined a competition and want to leave it.** There is no option to leave a competition after joining. You do not have to submit an offer.

**Contacting BAFO:** when the customer needs support, point them to:
- The "Contact us" form on the home page (`/`): "Name", "E-mail", "Subject", "Message", then "Send message".
- "Support and contact" at the bottom of the home page, which shows the contact options BAFO publishes.
- For large organisations: the "Request a quote" form at `/enterprise`.
- Never give an e-mail address or phone number of your own.

---

## 6. Not available yet

**How to answer:** when the customer asks about a feature in this list, say kindly: "This feature is not available in this release." Then give the alternative if there is one. Never promise a date, explain how to use it, or link to its pages.

- **Team management:** the "Team" page, adding members or users, roles, granting the award and purchase permissions, and "Team seats".
  - Alternative: the account works with the owner's user. For special cases, contact BAFO.
  - Note: the text "Choose a plan to issue competitions and add team members." and the plan lines "Two users / Three users" do not mean adding members works now.
- **Integrations and API:** "Integrations", the API, webhooks, ERP integration and supplier external references.
  - Alternative: ERP integration is part of the enterprise offer through "Request a quote" at `/enterprise`.
- **General export and import:** "Export offers log", "Export results", exporting the supplier book to CSV or Excel, and the general import/export pages.
  - Alternative: the "Result report" PDF from the "Report" tab. Supplier import **is available** from "Supplier book" → "Import".
- **"Best-and-final-offer round" (BAFO round):** inviting a shortlist to submit one final offer after closing.
- **"Sealed" competitions:** one sealed offer per participant, opened at closing.
- **"Final pricing window".**
- **Advanced rules:**
  - "Target price" / "Reserve price".
  - "Amount precision" with halalas.
  - "Result shown to participants" (such as publishing the awarded amount).
  - A "Minimum invitees" other than 2.
  - "Other templates".
  - Issuer view "Live during the competition".
  - "Cover selected invitees" and "Maximum covered participants".
  - Alternative: coverage is available only for all invitees without a plan.
- **The dashboard "Invoices" page.**
  - Alternative: the tax invoice is e-mailed as a PDF after each payment.
- **"Custom" plan and per-seat pricing.**
  - Alternative: "Request a quote" at `/enterprise`.
- **Promotional coupon codes.**
  - Alternative: vouchers issued to your company by BAFO (such as the value of unused passes) are accepted in "Coupon or voucher code".
- **Not built:** Google sign-in, restoring deleted competitions, a per-offer evaluation report, deletion approval, and signing in as another user.

**Old records:** a customer may find past competitions that are "Sealed" or have a "BAFO round" or "Final pricing window". They stay visible and keep working, so explain what they see:
- **"Sealed":** "Your offer is sealed. Offers are opened at closing, and nobody sees yours before then." The offer can be revised until closing.
- **"BAFO round":** a shortlisted participant submits one final offer that cannot be worse than their last offer and cannot be changed.
- **"Final pricing window":** before it, participants only see their own offer; during it, all offer rules apply.

Never offer to create a new competition with any of them.
