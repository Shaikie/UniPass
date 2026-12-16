# UniPass implementation status

UniPass is a keyless campus sandbox for the CoICT pilot. It is not a production deployment and does not move real money. For exact run evidence and open gates, see [ACCEPTANCE.md](ACCEPTANCE.md). For steps that require institutional or provider approval, see [EXTERNAL_REQUIREMENTS.md](EXTERNAL_REQUIREMENTS.md).

| Area | Available in the sandbox | Still required or deferred |
| --- | --- | --- |
| Accounts, membership and workspaces | Registration, sign-in, local verification/reset links, two-step authentication, manual membership review, invitations, suspension, verified guest checkout on opted-in public events, encrypted own-account academic details, plan-gated branding, privacy export and reviewed erasure requests | Approved institutional registry, live email and Google validation, institutional retention and live data-governance approval |
| Events, campaigns and attendance | Moderated publication, visibility, announcements, cover images, sales windows, voluntary/fixed campaigns, installments, consent-based campaign participation tracking, QR scan and attendance certificates | Live recurring payment mandates and operational accessibility/language review |
| Ticketing and seating | Sandbox checkout, holds and waitlists, reusable numbered layouts, adjacent group claims, private QR PDFs, single-use admission, ticket transfers, encrypted offline scanner queue, and eligible selected-ticket refunds | Live payment and ticket email, physical Android/browser and deployment/network smoke tests |
| Finance and reports | Balanced immutable sandbox ledger, fee rules, simulated provider costs, signed callbacks, statement comparison, isolated settlement scopes, two-stage expense approvals, dashboards and CSV/PDF/XLSX | Provider-authorized reconciliation and settlement, production-scale monitoring, real provider rules and financial sign-off |
| Institutions and partners | Hierarchy, formal leadership succession, subscriptions in sandbox, moderated marketplace, pickup and sandbox refunds, public partner feed and signed outbound outbox | Live vendor payouts, external subscriptions and approved partner destinations |
| Operations | Fresh Nginx/PHP-FPM Docker Compose rehearsal, MySQL and Chromium CI, load/concurrency checks, upgrade/restore drills, Redis scheduler/worker heartbeat and full Larastan level 8 | Production TLS, managed MySQL with binlogs, encrypted backups and verified RPO/RTO, real-site throughput and operational sign-off |

English and Kiswahili cover the main sandbox journeys. Full translation and provider/template parity require a separate verification pass; user-entered content is not translated. No app key, live service account, deployment or external send is required for sandbox testing.
