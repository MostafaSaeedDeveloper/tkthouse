# Legal and policy drafts (B3): for review, NOT published

**Nothing in this folder is live, approved or legal advice.** Each text states what the software does: facts taken from the code in PR 176. Placeholders in `[square brackets]` are business or legal decisions this work does not make: the legal entity, address, registration numbers, retention periods, legal basis, response times, fee and refund rules. A qualified reviewer must fill them in and approve the text before anything is published. Publishing is a separate website change that needs approval.

| File | Purpose | Replaces / changes |
|---|---|---|
| `01-privacy-policy-DRAFT.md` | Full privacy policy, EN + AR: website, app, ticket holders, payments, Firebase, WhatsApp, analytics, deletion, retention, third parties | `/privacy-policy` (EN only, "Jan 2026"). Supersedes `docs/store-compliance/privacy-policy-app-addendum-DRAFT.md` |
| `02-account-deletion-policy-DRAFT.md` | What deletion does, how to request it, what is kept, EN + AR | New page or section (store requirement) |
| `03-terms-changes-DRAFT.md` | Proposed corrections to the Terms, including the "TicketEasy" name | `/terms-and-conditions` |
| `04-refund-cancellation-DRAFT.md` | Refund and cancellation policy, EN + AR | `/terms-and-conditions#refunds` (today the refund rules live only inside the Terms) |
| `05-support-DRAFT.md` | Support / contact page text, EN + AR | `/contact` (store "support URL") |
| `06-ticketeasy-investigation.md` | Where "TicketEasy" comes from and what to decide | — |

Sources of facts: `docs/mobile/14-account-deletion.md` (data matrix), `docs/mobile/12-security-findings.md`, `docs/mobile/16-payments-sandbox.md`, `config/*.php`, `resources/views/front/layout/app.blade.php` (Google Analytics `G-2321WHVMSX` and Meta Pixel are loaded on website pages).
