# Changelog

## 1.1.0 – 2026-12-19

- **Digital seal.** Completed PDFs are signed with a certificate-based PDF digital signature that covers the whole file. PDF readers show who sealed the document and flag any change made afterwards.
- A self-signed seal certificate is created automatically. Admins can upload their own `.p12`/`.pfx` certificate or turn sealing off under *Administration settings → SignMe → Digital seal*.
- The certificate of completion and the audit trail record the seal certificate's fingerprint.
- *Verify signature* and the Verify page now also check the digital seal, including on PDFs from other sources.

## 1.0.0 – 2026-12-19

First release.

- Request signatures on any PDF from the Files app, and verify signed copies from Files.
- Signature, initials, date signed, full name, text and checkbox fields, for any number of signers, in any order or in sequence.
- Nextcloud users sign from a notification; outside signers sign through a private email link.
- Signed PDFs with a certificate of completion and a SHA-256 hash-chained audit trail, saved to Files.
- Notifications, activity stream, emails, Dashboard widget and unified search.
- Public verification page.
- Admin settings for sending groups, oversight groups and outside signers.
