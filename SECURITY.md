# Security

## Reporting a problem

Please don't open a public issue. Use *Security › Report a vulnerability* on
GitHub, so that it can be fixed before it becomes known. Only the latest version
gets fixes.

## What is protected, and from whom

Worth protecting: the books, the rest of the website, and the key on the e-reader.
Considered: strangers on the internet, others in the same Wi-Fi, a lost e-reader,
and a site that sends bad data to the e-reader.

Not covered: someone who controls the website's server or the e-reader itself.
KOReader has no protected storage, so the key lies readable on the device.

## Measures, along the OWASP Top 10:2025

| | |
| --- | --- |
| A01 Broken Access Control | Everything except pairing needs a device key or a signed-in editor. A key reaches only books, never other posts, and only while the user who connected it may edit. Forms in wp-admin check capability and nonce. |
| A02 Security Misconfiguration | Private by default: no public page, no public list. Answers aren't cached. A warning appears without HTTPS. |
| A03 Software Supply Chain Failures | No bundled third-party code and no build step. |
| A04 Cryptographic Failures | Keys: 256 random bits, only a hash is stored. The e-reader checks the certificate and the host name before it sends anything, and follows redirects only within the same site and never to http. |
| A05 Injection | Input is cleaned and checked against fixed formats, output is escaped, the few direct database queries are prepared. |
| A06 Insecure Design | The code for pairing works once, for ten minutes and five tries, also with parallel requests. Limits: 16 KB per request, 5000 books, 20 devices. Deleted books go to the trash. Nothing is put on the shelf without asking. |
| A07 Authentication Failures | One key per device, revocable on both sides. It ends after 180 days without use. No WordPress password on the e-reader. |
| A08 Software or Data Integrity Failures | Data from the site is checked on the e-reader before it is used. No `eval`, no deserializing of outside data. |
| A09 Logging & Alerting Failures | The settings page lists connections and wrong codes. A mail is sent when a device connects. The action `bookshelf_sync_event` serves other log plugins. Keys and codes are never logged. |
| A10 Mishandling of Exceptional Conditions | Unforeseen errors give a plain message without details. When in doubt, access is refused. Changes on the e-reader are kept until the site has confirmed them. |

This is the project's own assessment, not an independent audit or a certification.
