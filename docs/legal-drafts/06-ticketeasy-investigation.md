# "TicketEasy" on the Terms page: investigation

**Finding.** `resources/views/front/terms.blade.php` calls the platform **"TicketEasy" 12 times** (sections 1, 3, 6, 8, 9, 10, 11, 13, 14, 15). The **same page** calls it **"TKTHOUSE"** in its banner ("Please read these terms carefully before using TKTHOUSE.") and in the sections on chargebacks, force majeure, limitation of liability, the second "Account Deletion" and data collection. The rest of the site (privacy policy, cookie policy, e-mails, app) uses "TKT House" / "Tkt House".

**History (git).**
- The text arrived in the repository's first commit, `9c1a9ed` (2026-05-20). That was a bulk import of the whole application, with the commit message "Add maintenance page…".
- No later commit introduced or changed the name. The only later edit to the file is `4b91162`, which added `id="refunds"` to an existing heading.
- There is no earlier history in this repository. Nowhere else in the code, configuration, database seeders, e-mails or assets mentions "TicketEasy".

**Assessment (cannot be settled from the code).**

| Hypothesis | Evidence for | Evidence against |
|---|---|---|
| A template copied from another ticketing site, partly adapted | The name switches halfway through the document. Drafting notes were left in the text: "NEW POLICY (Integrated as requested)". "Account Deletion" appears twice with different wording. Delivery "via SMS" and "inside the TicketEasy wallet section" match no TKT House feature (tickets go out by e-mail, WhatsApp and the account/app) | — |
| A former product name of TKT House | — | Not found anywhere else: no logo, domain, e-mail or config |
| The legal entity or service provider behind TKT House | — | No entity name appears anywhere. The privacy policy names no controller |

**Risk.** Terms that name another brand may not bind customers to TKT House. They may also suggest a connection to a third party's trademark. Store reviewers compare the policy texts with the app's name.

**Proposed correction (for review; NOT applied).**
- Replace every "TicketEasy" with `[the legal name of the operator, e.g. "TKT House" / registered company name]`.
- Remove "NEW POLICY (Integrated as requested)".
- Merge the two "Account Deletion" sections.
- Fix the delivery methods.

See `03-terms-changes-DRAFT.md`.

**Decision needed from the owner.**
1. Who is the contracting party (registered name, address, registration number)?
2. Was "TicketEasy" ever a trading name of the operator? If it was, keep it as "formerly known as" only if counsel advises.
3. Is any of the copied text under a licence that requires attribution, or that forbids reuse?
