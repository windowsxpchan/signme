<p align="center">
  <img src="docs/banner.svg" alt="SignMe: free, open-source e-signatures for Nextcloud" width="100%">
</p>

<p align="center">
  <b>The free, open-source alternative to DocuSign, built right into your Nextcloud.</b><br>
  Send PDFs for signature, sign them from anywhere, and keep every signed copy on your own server.
</p>

<p align="center">
  <a href="https://github.com/windowsxpchan/signme/releases/latest"><img alt="Latest release" src="https://img.shields.io/github/v/release/windowsxpchan/signme?style=for-the-badge&color=0f766e&label=release&cacheSeconds=3600"></a>
  <a href="LICENSE"><img alt="MIT License" src="https://img.shields.io/badge/license-MIT-0f766e?style=for-the-badge"></a>
  <a href="https://github.com/windowsxpchan/signme/actions/workflows/lint.yml"><img alt="PHP lint" src="https://img.shields.io/github/actions/workflow/status/windowsxpchan/signme/lint.yml?branch=main&style=for-the-badge&label=lint"></a>
  <br>
  <img alt="Nextcloud 33 to 35" src="https://img.shields.io/badge/Nextcloud-33%20%E2%80%93%2035-0082c9?style=for-the-badge&logo=nextcloud&logoColor=white">
  <img alt="PHP 8.1+" src="https://img.shields.io/badge/PHP-8.1%2B-777bb4?style=for-the-badge&logo=php&logoColor=white">
  <img alt="Zero dependencies" src="https://img.shields.io/badge/dependencies-zero-success?style=for-the-badge">
  <img alt="Self-hosted" src="https://img.shields.io/badge/self--hosted-100%25-orange?style=for-the-badge">
  <img alt="10 languages" src="https://img.shields.io/badge/languages-10-blueviolet?style=for-the-badge">
</p>

<p align="center">
  <a href="#-features">Features</a> ·
  <a href="#-screenshots">Screenshots</a> ·
  <a href="#-install">Install</a> ·
  <a href="#%EF%B8%8F-how-it-works">How it works</a> ·
  <a href="#-faq">FAQ</a>
</p>

---

## ✨ Why SignMe?

Paying per seat or per envelope to get a contract signed adds up fast, and your documents end up on someone else's servers. **SignMe** gives your Nextcloud the signing workflow you know from commercial e-signature services, for free, under the MIT licence.

|  | **SignMe** | Typical hosted e-signature service |
|---|---|---|
| 💸 Price | **Free**, forever | Monthly subscription per user |
| 📨 Envelope limits | **Unlimited** | Capped by plan |
| 🏠 Where documents live | **Your Nextcloud** | Vendor's cloud |
| 🔍 Source code | **Open (MIT)** | Closed |
| 👥 Users and groups | **Your existing Nextcloud accounts** | Separate accounts to manage |
| 🧩 Integration | **Files, notifications, activity, dashboard, search** | Plug-ins and connectors |
| 🔏 Digital seal | **Certificate-based PDF signature, your own certificate or a generated one** | Vendor's certificate |
| 🔑 Password-protected PDFs | **Open protected PDFs, lock signed copies with AES-256** | Varies by plan |
| ⏰ Reminders and expiry | **Automatic reminders and expiry dates, included** | Varies by plan |
| 🔌 API and webhooks | **REST API and signed webhooks, included** | Higher-priced plans |
| 🎨 Branding | **Your logo, colour and company name, included** | Higher-priced plans |
| 📬 Bulk send and reports | **Included** | Business plans |

## 🚀 Features

- **📂 Request signatures straight from Files.** Every PDF gets *Request signatures* and *Verify signature* in its actions menu.
- **🎯 Click-to-place fields.** Signature, initials, date signed, full name, text, checkbox, dropdown, option-button groups and file attachments (for example "upload your ID"), colour-coded per signer.
- **🔀 Conditional fields.** Show a field only when a box is ticked, an option is picked or a dropdown has a certain value.
- **👥 Sign with colleagues or anyone.** Pick Nextcloud users (search follows your sharing settings) or invite outside people by email. They need no account.
- **📋 Templates.** Save a document you send often, with its fields, signing order, settings and roles like *Tenant* or *Landlord*. Use it in one click and just choose who signs. Share templates with Nextcloud groups so the whole team sends the same contract.
- **📬 Bulk send.** Send a template to up to 500 people at once, from a pasted list, a CSV file or a Nextcloud group. Each person gets their own copy, and a progress page lets you remind everyone who hasn't signed, retry copies that failed to send, void the rest and export a CSV.
- **📊 Reports.** Sent, completed and waiting envelopes, completion rate and typical time to sign, by month, sender and template, for the last 30 days, 90 days, 12 months or all time. Export as CSV. People who oversee all envelopes can see everyone's figures.
- **🔢 Any order or signing in order.** Each signer is notified when it's their turn.
- **🔐 Access codes.** Protect an outside signer's link with a code you give them separately, for example by phone. After 10 wrong codes the link locks and you're told; set a new code to unlock it.
- **🖊️ In-person signing.** Hand your tablet or laptop to someone in the office: they review and sign on your device, and the audit trail records that you hosted it.
- **↪️ Decline with a reason, or pass it on.** Signers can decline with a reason, or pass the request to the right colleague with a reason (you can turn this off). Senders can change any signer who hasn't signed yet.
- **⏰ Automatic reminders and expiry.** Remind whoever hasn't signed every day, every few days or every week, and let requests expire after 7 to 90 days. Admins set the defaults; senders can change them for each envelope.
- **✍️ Draw or type a signature.** Works with a mouse, trackpad, touch screen or stylus.
- **📄 Signed copies land in Files.** The finished PDF is saved next to the original and in each signer's *Signed documents* folder. Outside signers get a download link by email.
- **🧾 Certificate of completion.** Every signed PDF ends with pages listing the signers, their signatures and the full audit trail.
- **🔏 Digitally sealed PDFs.** Finished documents carry a certificate-based PDF signature. Adobe Acrobat Reader and other readers show who sealed it and flag any later change. Use a generated certificate out of the box, or upload your own `.p12` from a trusted provider.
- **⏱️ Trusted timestamps.** Optionally add an RFC 3161 timestamp from a public timestamp authority (DigiCert, Sectigo, FreeTSA or your own) to every seal, proving when the document was sealed. Only a SHA-256 fingerprint is sent to the service, never the document.
- **🔑 Password-protected PDFs.** Request signatures on PDFs that are locked with a password (RC4, AES-128 or AES-256): SignMe asks for it once and doesn't store it. Senders can also lock the signed PDF with a password of their choice (AES-256), and the digital seal still checks out.
- **🔐 Tamper-evident audit trail.** Every event is recorded with time and IP address, in a SHA-256 hash chain that shows if anything was altered.
- **✅ Verify any copy.** Check that a PDF is an unmodified completed document, from Files or from a public verification page.
- **🔔 Fully integrated.** Notifications, activity stream, emails, a Dashboard widget and unified search.
- **🌍 10 languages.** English, German, French, Spanish, Dutch, Italian, Brazilian Portuguese, Polish, Japanese and Simplified Chinese. Everyone sees SignMe in their own Nextcloud language, emails go out in each recipient's language, and outside signers get the sender's.
- **🔌 REST API and webhooks.** Create, send, remind, void and download envelopes, start bulk sends and read reports from other systems with a Nextcloud app password, and get a signed POST to your address when envelopes are sent, signed, passed on, completed, declined, voided or expire. See *Signatures → Integrations*.
- **🎨 Branding.** Put your company name, logo and accent colour on signing pages, emails and the certificate of completion.
- **🛡️ Admin controls.** Choose which groups may send, which groups oversee every envelope, and whether outside signers are allowed.
- **🪶 Zero dependencies.** Pure PHP with its own PDF engine. No Composer packages and no external services. PDF.js is bundled for viewing.

## 📸 Screenshots

<table>
  <tr>
    <td width="50%"><img src="docs/screenshots/files-menu.png" alt="Request signatures from the Files app"><br><sub><b>Start from Files.</b> Request signatures on any PDF.</sub></td>
    <td width="50%"><img src="docs/screenshots/prepare.png" alt="Placing signature fields for two signers"><br><sub><b>Place fields</b> for each signer, colour-coded.</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/sign.png" alt="Adopting a typed signature"><br><sub><b>Sign</b> by drawing or typing.</sub></td>
    <td><img src="docs/screenshots/envelope.png" alt="Envelope details with audit trail"><br><sub><b>Track every step</b> with a hash-chained audit trail.</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/verify.png" alt="Verifying a signed PDF"><br><sub><b>Verify</b> that a signed copy is genuine.</sub></td>
    <td><img src="docs/screenshots/dashboard.png" alt="SignMe dashboard widget"><br><sub><b>Dashboard widget</b> for what's waiting on you.</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/list.png" alt="List of sent envelopes"><br><sub><b>All your envelopes</b> in one place.</sub></td>
    <td><img src="docs/screenshots/admin.png" alt="SignMe admin settings"><br><sub><b>Admin settings</b> for senders, oversight and outside signers.</sub></td>
  </tr>
</table>

## 📦 Install

**Requirements:** Nextcloud 33 to 35, PHP 8.1 or newer with zlib, and a working mail server if you want outside signers.

### From a release (recommended)

1. Download `signme-<version>.tar.gz` from the [latest release](https://github.com/windowsxpchan/signme/releases/latest).
2. Extract it into your Nextcloud `apps/` folder, so you end up with `apps/signme`.
3. Enable it:

```bash
sudo -u www-data php occ app:enable signme
```

### From source

```bash
cd /var/www/nextcloud/apps
git clone https://github.com/windowsxpchan/signme.git
sudo -u www-data php ../occ app:enable signme
```

Then open **Administration settings → SignMe** to choose who can send, and you're ready to go. There is no build step.

Automatic reminders and expiry run as a Nextcloud background job every hour. Use **Cron** as the background-jobs mode (*Administration settings → Basic settings*) so they run on time even when nobody is using Nextcloud.

## ⚙️ How it works

1. **Send.** Choose *Request signatures* on a PDF in Files, add signers, place fields and send.
2. **Notify.** Nextcloud users get a notification, an activity entry and an email. Outside signers get a private email link. Anyone who hasn't signed gets reminders on the schedule the sender chose, and the request expires on its expiry date.
3. **Sign.** Each signer accepts the electronic-signature consent, fills their fields and finishes.
4. **Seal.** When everyone has signed, SignMe stamps the fields onto the PDF, adds a certificate of completion, seals the PDF with a digital signature, records the SHA-256 of the result and saves the copies.
5. **Verify.** Anyone can later check a copy against the recorded fingerprint, or open it in a PDF reader to check the digital seal.

The originals and signed PDFs that SignMe relies on are kept in the app's own storage, so editing or deleting a copy in Files can't change what was signed.

## 🔒 Security

- Outside-signer links are long random tokens. Only their SHA-256 hashes are stored, and bad links are throttled by Nextcloud's brute-force protection.
- Every action is written to an append-only audit trail where each entry hashes the one before it.
- Signed PDFs are fingerprinted with SHA-256 for later verification and sealed with a PDF digital signature (PAdES-compatible `adbe.pkcs7.detached`, RSA with SHA-256) covering the whole file.
- The seal's private key is stored encrypted with your Nextcloud's secret.
- Trusted timestamps (optional, RFC 3161) are embedded in the seal as a signature timestamp. SignMe sends the timestamp service only the SHA-256 of the seal's signature value. If the service is unreachable, the document is still sealed and the audit trail says why.
- The password of a protected upload is used once to make an unlocked working copy and is never stored. The audit trail records the fingerprints of both files.
- A password chosen to protect the signed PDF is stored encrypted with your Nextcloud's secret until the envelope is finished, and never sent back to a browser. Nobody holds the PDF's owner password, so the "no changes" restriction can't be lifted with it.
- Access codes are stored as password hashes. Wrong codes are throttled, and the link locks after 10 failures until the sender sets a new code.
- Webhook secrets are stored encrypted and shown only once. Each delivery carries an `X-SignMe-Signature: sha256=…` HMAC of the raw body, so your receiver can check it came from your Nextcloud.
- Signer attachments are limited to PDF, PNG and JPEG up to 10 MB, checked by their content, kept in the app's storage, listed with their SHA-256 on the certificate of completion, and only downloadable by people who can see the envelope.
- Logos must be PNG or JPEG (no SVG), up to 512 KB.
- All pages run under Nextcloud's strict content security policy. Nothing is loaded from other sites.

Found a security issue? Please open a private [security advisory](https://github.com/windowsxpchan/signme/security/advisories/new) rather than a public issue.

## ❓ FAQ

<details>
<summary><b>Are these signatures legally binding?</b></summary>

SignMe creates <i>simple electronic signatures</i>: the signer's consent, their signature mark and a detailed audit trail. Many jurisdictions accept these for everyday agreements, but some documents need advanced or qualified signatures. Check what applies to you. This is not legal advice.
</details>

<details>
<summary><b>Does it use certificate-based (PKI) digital signatures?</b></summary>

Yes, as a seal. When a document is completed, SignMe signs the whole PDF with a certificate, so any PDF reader can show that it hasn't changed since. By default SignMe creates a self-signed certificate for your server: readers then show the signer's identity as <i>unknown</i>, while the "not modified" check still works. For a seal that shows as trusted everywhere, upload a document-signing certificate from a provider on the Adobe Approved Trust List under <i>Administration settings → SignMe → Digital seal</i>.

Individual signers don't get their own certificates. Their signatures are electronic signatures backed by the audit trail, and the server's seal protects the finished document.
</details>

<details>
<summary><b>Do outside signers need a Nextcloud account?</b></summary>

No. They get a private link by email, sign in the browser, and receive a download link for the finished document.
</details>

<details>
<summary><b>Can I connect it to other systems?</b></summary>

Yes. Open <i>Signatures → Integrations</i> for the REST API and webhooks. API calls use a Nextcloud app password and run with your own permissions. For example, an HR system can start an envelope from a template and hear back through a webhook when it's completed, then download the signed PDF.
</details>

<details>
<summary><b>Can I use it on mobile?</b></summary>

Yes. The signing page works on phones and tablets, and you can draw your signature with a finger.
</details>

## 🗺️ Roadmap

- [x] Certificate-based digital seal on completed PDFs (1.1.0)
- [x] Trusted timestamps (RFC 3161) on the seal (1.3.0)
- [x] Templates for documents you send often (1.4.0)
- [x] Password-protected PDFs: open protected uploads, protect signed copies (1.1.0)
- [x] Scheduled reminders and expiry dates (1.2.0)
- [x] Translations: 9 languages besides English (1.5.0)
- [x] Access codes, more field types, conditional fields, attachments, decline and pass on, in-person signing, REST API and webhooks, branding (1.6.0)
- [x] Bulk send and reports with CSV export (1.7.0)
- [ ] Nextcloud App Store listing

## 🤝 Contributing

Issues and pull requests are welcome. The code is plain PHP and ES modules with no build step: link the folder into `apps/signme` of a test Nextcloud and start hacking. Please run `php -l` on changed files, `php tests/seal_test.php`, `php tests/crypt_test.php`, `php tests/timestamp_test.php` and `php tests/l10n.php --check` before opening a pull request. CI does the same.

### 🌍 Translating

Translations live in `l10n/<language>.json`. To add or update one:

1. Run `php tests/l10n.php --keys > l10n/<code>.json`, using a Nextcloud language code such as `sv` or `pt_PT`. This writes every English string with an empty translation. Fill them in, and set `pluralForm` to Nextcloud's rule for that language (copy it from the same file in Nextcloud's `core/l10n` folder).
2. Keep placeholders such as `%s`, `%1$s`, `%n` and `{name}` exactly as they are.
3. Run `php tests/l10n.php`. It reports missing or unused strings, placeholder mistakes and wrong plural counts, and writes the matching `l10n/<code>.js` file.

The certificate of completion and the audit trail entries stay in English on purpose: they are part of the signed record, and the PDF's built-in fonts can't show every script.

**Native speakers wanted.** The current translations were written without native-speaker review. If you speak one of these languages, corrections are very welcome, especially to the electronic-signature consent text and the emails. Please open a pull request or an issue.

## 📄 License

SignMe is released under the [MIT License](LICENSE). Bundled [PDF.js](https://mozilla.github.io/pdf.js/) is licensed under Apache-2.0 (see `js/vendor/PDFJS-LICENSE`).

<sub>DocuSign is a trademark of its owner. SignMe is an independent project and is not affiliated with or endorsed by DocuSign, Inc. or Nextcloud GmbH.</sub>
