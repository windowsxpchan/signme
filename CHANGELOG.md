# Changelog

## 1.7.0 – 2026-12-23

- **Bulk send.** Choose *Bulk send* on a template to send it to up to 500 people at once: paste a list (name, email and an optional access code), load a CSV file, or pick a Nextcloud group you belong to. Each person gets their own copy. People whose email belongs to a Nextcloud account sign as that user.
- A *Bulk sends* tab and a progress page for each send: remind everyone who hasn't signed (the sender is skipped), retry copies that failed to send, void all unsigned copies, and export a CSV. Large sends finish in the background.
- **Reports.** A new *Reports* page shows sent, completed and waiting envelopes, the completion rate and typical times to open and complete, by month, sender and template, for 30 days, 90 days, 12 months or all time. People who oversee all envelopes can switch to everyone's figures. Export as CSV; cells that a spreadsheet would run as formulas are escaped.
- API: `GET/POST /batches`, `GET /batches/{id}` and `GET /reports`.
- Translations for all new text in the 9 languages.
- A database migration adds the bulk send tables. Run `occ upgrade` after updating.

## 1.6.1 – 2026-12-21

- **Softer signing consent.** The consent no longer states that a drawn or typed signature *is* the legal equivalent of a handwritten one, which isn't true everywhere (in the EU, for example, a simple electronic signature is not automatically equivalent). It now says the signer agrees to sign electronically and intends the signature to have the same effect as a handwritten one, as far as the law allows. Updated in all 10 languages.

## 1.6.0 – 2026-12-21

- **Access codes.** Senders can protect an outside signer's link with a code they share separately. Wrong codes are throttled; after 10 the link locks, the sender is emailed, and choosing *Change* with a new code unlocks it.
- **More field types.** Dropdowns, option-button groups and file attachments (PDF, PNG or JPEG up to 10 MB), alongside the existing types. Attachments are listed with their SHA-256 on the certificate of completion and can be downloaded from the envelope page.
- **Conditional fields.** A field can be shown only when a checkbox is ticked or not, an option is picked, or a dropdown has a value.
- **Decline with a reason, and pass it on.** Signers can pass their request to someone else with a reason, which the sender can turn off per envelope. Senders can change any signer who hasn't signed yet, for example to set a new access code. Everything is recorded in the audit trail.
- **In-person signing.** Mark a recipient as signing in person, then choose *Start in-person signing* to hand your device over. The audit trail records who hosted it.
- **REST API and webhooks.** A new *Integrations* page. The OCS API lists, creates (from a PDF or a template), sends, reminds, voids and downloads envelopes and their audit trail, using a Nextcloud app password. Webhooks deliver signed JSON for envelope events and are retried twice.
- **Branding.** Admins set a company name, logo and accent colour for signing pages, emails and the certificate of completion.
- Translations for all new text in the 9 languages, a review of the existing consent wording, and an invitation for native speakers to review.
- Fixes: reminders are no longer sent to a locked link, and keeping the same signer with a new access code sends a fresh invitation instead of a "no longer needed" email.
- A database migration adds the new recipient and field columns and the webhooks table. Run `occ upgrade` after updating.

## 1.5.0 – 2026-12-20

- **Translations.** SignMe is now fully translatable and ships in German, French, Spanish, Dutch, Italian, Brazilian Portuguese, Polish, Japanese and Simplified Chinese, alongside English.
- Every page, dialog, the Files actions, notifications, activity, search results, the Dashboard widget and the admin settings follow each person's Nextcloud language. Dates use Nextcloud's date format for that language.
- Emails go out in each recipient's Nextcloud language. Outside signers get the sender's language.
- The certificate of completion and the audit trail entries stay in English on purpose: they are part of the signed record, and the PDF's built-in fonts can't show every script.
- New `tests/l10n.php` finds every translatable string, checks each translation for missing strings, placeholder mistakes and plural forms, and builds the `l10n/*.js` files. CI runs it.

## 1.4.0 – 2026-12-20

- **Templates.** Choose *Save as template* in the sidebar while preparing a document. A template keeps the PDF, fields, signing order, reminder and expiry settings, password protection choice and message.
- **Roles.** Give each recipient an optional role, like *Tenant* or *Landlord*. In a template, roles stand in for people: fill them in each time, or keep specific people as defaults.
- New *Templates* tab, and a *Start from a template* list on the *Request signatures* page. Owners can rename templates, share them with Nextcloud groups they belong to (admins: any group), or delete them. People in a shared group can use a template but not change it.
- To change a template's document or fields, use it, adjust the draft and choose *Update template*. Envelopes already created from a template are not affected.
- The audit trail notes which template an envelope came from. A database migration adds the templates table and recipient roles.

## 1.3.0 – 2026-12-20

- **Trusted timestamps.** Admins can add an RFC 3161 timestamp from a timestamp authority to every digital seal (*Administration settings → SignMe → Digital seal*). It proves when the document was sealed and keeps the seal verifiable after its certificate expires. Off by default; saving the setting sends one test request.
- Only the SHA-256 of the seal's signature value is sent to the timestamp service. If it fails, the document is sealed without a timestamp and the audit trail records why.
- The audit trail, the certificate of completion and *Verify signature* show the timestamp time and authority, and Verify reports a timestamp that does not check out.

## 1.2.0 – 2026-12-20

- **Scheduled reminders.** Senders choose to remind anyone who hasn't signed every day, every 2 or 3 days, or every week, up to 10 times per signer. Reminders go only to whoever's turn it is, and the audit trail marks them as automatic.
- **Expiry dates.** Requests can expire 7, 14, 30, 60 or 90 days after sending. An expired envelope can no longer be signed; the sender and signers are notified and emailed, and signing links show that the request expired.
- Signing emails mention the expiry date.
- Admins set the default reminder schedule and expiry for new envelopes under *Administration settings → SignMe*.
- New *Expired* status and filter in the envelope list, search, notifications and activity stream.
- An hourly background job does the work; a database migration adds the new settings.

## 1.1.0 – 2026-12-19

- **Digital seal.** Completed PDFs are signed with a certificate-based PDF digital signature that covers the whole file. PDF readers show who sealed the document and flag any change made afterwards.
- A self-signed seal certificate is created automatically. Admins can upload their own `.p12`/`.pfx` certificate or turn sealing off under *Administration settings → SignMe → Digital seal*.
- The certificate of completion and the audit trail record the seal certificate's fingerprint.
- *Verify signature* and the Verify page now also check the digital seal, including on PDFs from other sources.
- **Password-protected PDFs.** Senders can request signatures on PDFs protected with RC4, AES-128 or AES-256: SignMe asks for the password once, doesn't store it, and works on an unlocked copy. PDFs that only restrict editing open without a password.
- **Protect the signed PDF.** A new option when preparing an envelope locks the finished PDF with a password chosen by the sender (AES-256). Emails and the signing page tell signers to ask the sender for it, and the digital seal still covers the whole file.
- Verify recognises the protected upload as well as the unlocked working copy.

## 1.0.0 – 2026-12-19

First release.

- Request signatures on any PDF from the Files app, and verify signed copies from Files.
- Signature, initials, date signed, full name, text and checkbox fields, for any number of signers, in any order or in sequence.
- Nextcloud users sign from a notification; outside signers sign through a private email link.
- Signed PDFs with a certificate of completion and a SHA-256 hash-chained audit trail, saved to Files.
- Notifications, activity stream, emails, Dashboard widget and unified search.
- Public verification page.
- Admin settings for sending groups, oversight groups and outside signers.
