# FB-10 · Colombo collection and recovery demonstration

Open [Sign In](http://127.0.0.1:8090/login). Use separate browser profiles for Admin and Recycler so the sessions stay independent. The demo is local only. Use fictional details even when submitting new forms.

## Start and inspect

From the repository root, use Bash, Docker Compose v2.24.4 or later with support for `!override` and `!reset`, and OpenSSL. Tested with Compose 5.5.1.

```bash
D=database/demo/fb10/demo
"$D" start
"$D" seed
"$D" check
"$D" status
```

The launcher combines the repository Compose file with this directory's override. It uses the original Dockerfile and Apache site. The first build needs network access. Only the demo web server and [phpMyAdmin](http://127.0.0.1:8091/) publish ports, both on loopback. In phpMyAdmin use the local Compose account `app_user` with password `user_pass` and select `ecolot_test_fb10`. MySQL has no published host port. Use the UI for changes so application validation, authorization and audit events apply.

The DB initializer changes only the canonical schema's database qualifier, then loads the two Staff activation tables and the postal areas, categories, items and collection policy from sections 1–4 of the existing seed. The PHP seed checks its container, paths, DB host, database name, server hostname, demo marker, foreign keys and SMS configuration before writing. A MySQL advisory lock serializes seed runs. Existing installations retain their data. If seeding is interrupted, use a new project as described below.

Private PDFs stay in the project's storage volume. An empty SMS configuration replaces the local configuration, provider environment variables are empty and both Notify.lk hostnames resolve to loopback. The only delivery action in the guide uses the disposable fake dispatcher. Public and Recycler registration OTP delivery is unavailable. The seeded mobile-verified users allow sign-in without an OTP.

## Sign-in sheet

All active fictional accounts use **LotDemo!4826**. These numbers are test identifiers. Never message them or reuse the password outside this project.

| Mobile | Person or organization | Use |
|---|---|---|
| 0770098001 | Malini Jayawardena | Admin |
| 0770098002 | Kasun Abeyratne | Municipal Officer who owns the schedules and awards |
| 0770098003 | Dinesh Silva | Collector with an outstanding submission |
| 0770098004 | Pavithra Gunaratne | Officer with no obligations |
| 0770098005 | Shan Perera | Collector eligible for deactivation |
| 0770098006 | Nimali Fernando | Disabled, sign-in denied |
| 0770098010–0770098015 | Nadeesha, Arun, Hiruni, Rizwan, Anjali, Ishara | Public Users in the six seeded areas, respectively |
| 0770098020 | Kelani Circuit Recovery | Main Recycler, awards, bids and three pending changes |
| 0770098021 | Lihini Materials | High-risk and industrial eligibility, competing bidder |
| 0770098022 | Mora Component Works | Expired licence, renewal awaiting review |
| 0770098023 | Kotte Resource Loop | Registration awaiting initial document review |
| 0770098024 | Biyagama Reclaim | Document accepted, scope awaiting verification |
| 0770098025 | Serendib Parts Exchange | Rejected registration, see Admin review notes |
| 0770098026 | Diyawanna Reuse | Inactive Office capability, eligible for restoration |
| 0770098027 | Siyane Recovery | Replacement document approved, fresh scope still required |
| 0770098034 | Mahesh Weerasekara | Pending Officer invitation, set a password by activation |

## Recommended presentation order

Show the baseline reports first. Approvals, bids, withdrawals and deactivations change what subsequent screens show.

### 1. Admin overview and reports

Sign in as Malini. Compare the dashboard to [Reports](http://127.0.0.1:8090/admin/reports). Select All time, Last 30 days and Last 7 days. Print the E-Lots & Bids view and inspect Audit Records. Collection counts use actual pickups. Awards use winning bid values, not cash received.

| Baseline | Values immediately after seed |
|---|---|
| Accounts | 21 users including 8 Recycler applications and 1 staged Officer |
| Staff requests | 6 applications, 2 pending, 3 approved, 1 rejected |
| Recycler review | 5 verified, 2 pending, 1 rejected, 11 scope records, 2 renewal submissions |
| Capability changes | 3 pending, 1 approved, 1 rejected |
| Catalogue | 6 canonical categories, 51 items, 2 rules |
| Collection | 14 schedules, assignments, requests and collection records, 13 verified batches |
| Weight | 187 items, 502.550 kg collected, 497.350 kg verified, 5.200 kg still under review |
| Lots | 13 total, 6 open windows, 1 closed window awaiting award, 1 pending verification, 2 awarded, 3 completed |
| Bids | 17 total, 6 submitted, 5 winning, 5 rejected, 1 withdrawn |
| Award outcomes | LKR 60,100 completed + 8,900 scheduled + 21,400 pending = **90,400** |
| Initial audit | 40 workflow events before interactive use |

### 2. Staff and catalogue

- Open [Staff requests](http://127.0.0.1:8090/admin/users?view=requests). Kavindi is a native application awaiting checks. Naveen is the CSV example. For the simulated independent confirmation, use the fictional council personnel desk's matching entry CMC-FB10-301, Collector, 0770098031. Confirm the appointment only after comparing those details. Verification is attested at approval, with no separate verified-pending database status. Review Sajith's rejection and Amaya's approved request. [Apply online](http://127.0.0.1:8090/register/staff) in a signed-out session for an additional example.
- Mahesh is already staged. Run `database/demo/fb10/demo activation` once to receive the next queued code locally. Use the number printed alongside it on [Activate Staff](http://127.0.0.1:8090/staff/activate) with a new password of at least 12 characters. Codes are single-use and expire 24 hours after staging. The command consumes one job and never reprints a previous code. If expired, process any expired queue entries and stage Amaya or Farah with **Stage Test Staff Account**. Run the command again for the new job. The encrypted queue key stays under `${XDG_STATE_HOME:-$HOME/.local/state}/ecolot-fb10/key`. Keep it with the corresponding volumes.
- Edit [Shan](http://127.0.0.1:8090/admin/staff/5). Sign in as Shan separately, deactivate with a reason and explicit confirmation, then reload his dashboard. Try [Dinesh](http://127.0.0.1:8090/admin/staff/3) before completing the pending collection to demonstrate the restriction.
- Open [Categories and Items](http://127.0.0.1:8090/admin/categories-items). Compare supported items, UPS review requirements, excluded items, inactive Telephone / Fax / Intercom equipment and the medium default for Inverters / VFDs. In [Risk Rules](http://127.0.0.1:8090/admin/risk-rules), compare damaged Computer hardware (active HIGH) with damaged Network equipment (inactive rule, LOW fallback). Use another accepted item to demonstrate setting and deactivating a rule.

### 3. Recycler operations and connected history

Sign in as Kelani. Open [Eligible E-Lots](http://127.0.0.1:8090/recycler/eligible-e-lots) and [My Bids](http://127.0.0.1:8090/recycler/my-bids).

- EID-007, apartment fans, has a competing offer. Try an invalid amount below LKR 100, then place LKR 6,500. EID-008, network equipment, has an existing LKR 32,500 bid. Revise to LKR 34,000. Withdrawal permanently ends that bid. EID-009 already illustrates withdrawal.
- EID-010 contains damaged computers. Compare Kelani with Lihini before changing permissions. EID-011 needs industrial capability and scope. Siyane lacks scope on its replacement document even for ordinary domestic lots.
- [Awards](http://127.0.0.1:8090/recycler/awarded-e-lots) shows EID-001 and 003 completed, 004 scheduled and 005 pending. EID-002 was won by Lihini. Kelani's [Reports](http://127.0.0.1:8090/recycler/reports) show 8 bids, 4 wins and LKR 75,900 awarded. Compare with Admin totals and try the date filters.
- Follow EID-001 from Nadeesha's public pickup through Dinesh's assigned collection and Kasun's verification to the 9 printers/scanners weighing 74.250 kg. Compare the LKR 18,500 winning bid and completed handover across Officer, Recycler and Admin reports.
- As Kasun, review the pending LED batch, inspect EID-013 for Officer verification or award the closed EID-006 to the highest eligible offer (Lihini, LKR 9,200). Reopen Lihini's Awards page. Record handover as the Officer using the existing workflow. No cancelled-award or rebidding policy was changed.

### 4. Licence review and capabilities

Use [Recycler verification](http://127.0.0.1:8090/admin/recycler-verification) as Admin and [Profile](http://127.0.0.1:8090/recycler/profile) in a separate Recycler session.

- Kotte, ID 23, has a synthetic PDF. Inspect the document, approve the licence, propose Domestic E-Waste / RECYCLING / standard risk with SWML, page 1, then verify that exact document. Approve the matching capability and activity before the final registration. Biyagama, ID 24, already has an Industrial proposal ready to inspect. Serendib, ID 25, requested a category outside its document.
- Kelani, ID 20, has a Domestic high-risk update supported by verified scope. Approve it to reveal EID-010. For the Industrial addition, first propose and verify the corresponding standard-risk scope from page 1. The Automobile removal has no open obligation.
- Diyawanna, ID 26, can request **Restore category capability** for Office at standard risk. Approve from Admin to regain Office visibility. Inspect its rejected Industrial request and approved removal history.
- Mora, ID 22, has an expired licence. Inspect the submitted replacement PDF. Approval alone does not grant permission. Re-establish Office scope against the new document. Siyane, ID 27, starts at that intermediate step for Domestic scope.

### Stop or get a fresh demo

```bash
database/demo/fb10/demo stop
database/demo/fb10/demo start
```

**Data-loss warning.** Do not use `down -v`, delete volumes or prune Docker. Those operations can permanently destroy the database, evidence and invitations. The safe reset below switches to new volumes without deleting the previous ones. Use a new unused lowercase suffix each time.

```bash
D=database/demo/fb10/demo
"$D" stop
export FB10_SUFFIX=-round2
"$D" start
"$D" seed
"$D" check
```

Keep the suffix exported for every command in that round. To return, stop the new round, run `unset FB10_SUFFIX`, then start the original. Only one round can own 8090 and 8091. The default project's volumes are `ecolot-fb10_mysql8` and `ecolot-fb10_app_storage`. New rounds calculate deadlines from their own seed date. Repeating seed never extends deadlines or clears changes.
