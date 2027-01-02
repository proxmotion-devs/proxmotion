# Agent handoff: where testing stands and how to continue

Written on 2026-12-16 at release **1.0.3**, when work moved from Claude Code to other agents
(Gemini CLI, Codex) and people on the same workstation. It is the starting point for anyone
who picks up real-system testing without the history of earlier conversations. Keep it
current: update the *State* and *Next* sections whenever you finish or start a group.

- Rules, architecture and commands: [AGENTS.md](../../AGENTS.md). Read it first.
- Every reconciliation status and open check, with an ID: [test-backlog.md](test-backlog.md).
- What is verified on real systems: [AGENTS.md §10](../../AGENTS.md#not-yet-verified-against-real-systems)
  and [Features.md §17](../wiki/Features.md).
- The test lab of the maintainers' workstation is described in a **local, uncommitted** file,
  `.lab/LAB.md`. It holds real addresses, so it must never be committed (AGENTS.md §7 rule 12).
  If it does not exist on your machine, you have no lab; work with faked tests only.

## 1. State

**2027-01-02, rc.7 preparation:** #549–#566 added scheduler, module scope/lifecycle, security bulletin, Cloudflare and monitoring corrections. #567 adds security audit fixes and fail-closed kernel isolation. The three-night daily backup trial passed on Jan 1; weekly BS4 is due Jan 5. The current real-system evidence is in the [backlog](test-backlog.md). Continue the open checks with bounded lab resources; prioritize weekly backup evidence, native sandbox deployment and long-run usage. Live Cloudflare needs an approved zone/token.

**2026-12-23, after 1.0.8:** main also has Telegram and Discord (#454), Google Drive (#455), Windows and
NAS shares (#456), downloads from Proxmox Backup Server (#457) and the download address (#458), in no
release yet. Real archives went through the last three on the lab, and SM1, SM3, PD1, PD2 and DA1 of backlog
§20.2k–20.2m and the security round (§20.2n) passed. The billing modules cover 1.0.8 in proxmotion-WHMCS
(pull request 10 left) and proxmotion-WISECP (pull request 1); neither ran in a real installation. GD1–GD3,
SM2 on a QNAP or Synology and DA2 with Let's Encrypt wait for accounts, devices and a domain of the maintainers.

**2026-12-20 second round:** on v1.0.6-beta.5 plus PRs #359 (locale per page) and #360
(Harbor on narrow screens), SV9, SV13, RP1, RP2, RP4, RP5, MP2–MP7, PS1–PS3 and PS5–PS7 passed.
RP5 stopped the scheduler and worker for two hours: the gap was recovered from RRD and the
traffic totals stayed consistent. RP3 (spreadsheet import), RP8 and PS4 remain partial. PS6
found that theme packages refuse Harbor's SVG asset and that PHP's 2 MB upload limit caps
package size; see the backlog entries.

**2026-12-20 continuation:** the development lab is on v1.0.6-beta.5 plus `7288acd9`
(PRs #345–#348). The performance indexes migrated successfully, both themes built,
Redis and the queue/scheduler/console proxy were healthy. Native release archive installation,
AD7/AD11 and BG1–BG3/BG5–BG6 passed, as did SV3–SV5 and SV7–SV8. PR #345 preserves
retained backup records under limited Proxmox visibility, #346 encrypts admin browser history,
and #347 adds gated UUID search. See §20 for redacted evidence.

**2026-12-19 continuation:** the dedicated development panel runs `1.0.6-beta.3`
plus the merged GA hardening through `b48be58a` (PRs #321–#329). Fresh dependencies,
Default and Harbor builds and services were verified. The browser smoke confirmed
noVNC, xterm.js, Reverb, both recipe and guest-script editors, the CSP Report-Only
header and strict console origins. Default was restored. See AD11 for redacted
observations, including the prior production-mode listener and TLS proxy. Native
installation remains open. Prior checked items retain their evidence.

**Tagged version:** v1.0.3 on main. The [release notes](../releases/1.0.3.md)
describe the scale fixes. The [release workflow](https://github.com/proxmotion-devs/proxmotion/actions/runs/49896224955)
failed during image build setup and skipped the native archive. Confirm publication
before planning a release-artifact upgrade. The [1.0.3 reconciliation](test-backlog.md#103-reconciliation)
records existing evidence through 2026-12-17.

**Verified on a real Proxmox VE 9.3.1 lab** (nested, three-node cluster with Ceph RBD, HA and
ZFS replication, plus a standalone node), in the runs of 2026-12-06 to 2026-12-16:

- provisioning (full and linked clones), reinstalls, power, suspensions, terminations;
- moves within a cluster, between clusters and standalone nodes, and to other locations;
- disk moves, template copies, snapshots and backups (directory, NFS, Proxmox Backup Server);
- guest scripts on Debian, Ubuntu, AlmaLinux, Rocky, openSUSE, Arch, FreeBSD 14/15 and
  Windows Server 2022 (which counts for Server 2016–2025 and Windows 10/11, maintainers'
  decision 2026-12-11);
- most bundled app recipes, the console, the firewall, isolation, anti-spoofing and LXC;
- the native installer and its upgrade, rDNS through PowerDNS, webhooks, email retries;
- **scale (S1):** 161 servers ordered through the API, 30–60 at once, with no duplicate VMID or
  address. The two bugs found were fixed in #152 and #153.

The details, with dates, are struck through in AGENTS.md §10 and listed in Features.md §17.

## 2. Next, in order

Retain the completed AD, AP, BG, SV, RP, MP and PS evidence in §20. Finish the partial
RP8, then IPv6 V1 on the lab's ULA pool for Ubuntu, a RHEL-family template and
FreeBSD (Debian 13 passed on 2026-12-17), then eligible Proxmox edge cases. SV6 retains the
keyboard and scale assertions.
AD9 retains its audit-log page assertion. Skip WHMCS, WISECP, Windows-only portions
and the externally blocked items until their prerequisites or maintainer decisions
are available.

The IDs refer to [test-backlog.md](test-backlog.md). Start with the first open eligible
item in the list below. E1, E2, E4 and E6 passed on the PVE 9.3.1 lab. E5 needs an available
ZFS target. E7 needs capacity for ten disposable guests. Retain the individual
prerequisites of each open item.

1. **Existing lab first**, as each check's prerequisites allow:
   - backlog §2 (new features: E, D, N, T, A, K, R items);
   - §3 regression G1–G15, with TLS and Windows portions following their preparation groups;
   - §6 topology TM1–TM6 and remaining T10–T17, including disk moves on shared storage
     and of a stopped server, subject to each storage and hardware prerequisite;
   - §8 networking, §10 Linux and FreeBSD (including the FreeBSD ISO path), and §11
     recipes with available prerequisites;
   - §12 backups B1–B7, §13 dashboard U1–U6, §17 S2 (24-hour scheduler run) and S4
     (dashboard with 50 Proxmox tasks).
2. **Small preparation:**
   - Proxmox Backup Server with a pool-limited token (B-items);
   - prepare the PowerDNS reverse zone for the remaining Windows PTR case;
   - native upgrade with `sudo proxmotion upgrade` from 1.0.2 to 1.0.3 after the archive is
     published, Let's Encrypt and the console through TLS;
   - Reverb over `wss://` with 2FA;
   - IPv6 V1–V7 (needs an IPv6 block on the lab).
3. **Windows:** M1–M7 and the Windows portions of earlier groups passed on Server 2022 on 2026-12-24
   (1.0.9-beta.1). Templates with a TPM are not tested (maintainers' decision, T15).
4. **Needs systems or decisions the maintainers must provide:**
   - WHMCS W1–W11 (a real WHMCS 8/9; this decides production readiness);
   - WISECP P1–P6;
   - a real mail provider (H1);
   - MariaDB 10.11 and MySQL 8 with existing data (DB1–DB3);
   - public GHCR images for the Docker path;
   - arm64 and CloudLinux hardware or licences.

### E1 selection checklist

E1 passed after the power-state fix. The checklist records how E1 was verified
and can be reused for a future regression.

- [ ] Confirm authorisation for E1 on the dedicated lab and record the claim in the
  local claims file before preparing fixtures or changing shared lab state. Use a test
  administrator and the dedicated test pool. Use disposable panel-managed guests and
  keep the cluster and inventories stable during comparison. Record the version actually
  installed on the test panel and the Proxmox version on the test nodes.
- [ ] Prepare or identify at least three non-terminated test guests on source node A,
  including a running and a stopped guest. Identify a terminated panel record from A and
  an active guest assigned to peer node B as exclusion controls. Have B and a matching
  storage available for the evacuation dialog. Verify the fixtures in the panel inventory
  and confirm running/stopped state in Proxmox using its UI or read-only API.
- [ ] Open the source node's admin page and choose **Move servers to another node**. Compare the dialog
  against the inventory. Each non-terminated guest assigned to A must appear exactly
  once with its current state. The terminated record and the guest on B must be absent.
  Close the dialog without submitting a move. Confirm no move task or evacuation audit
  event was created and node maintenance state stayed as it was.
- [ ] Record UTC date and time, panel version/commit, Proxmox version, topology and
  storage type, token role scope, and an anonymised expected/actual list with each
  guest's node, panel lifecycle state and Proxmox power state. Capture a redacted
  screenshot or transcription of the dialog and the before/after task and audit check.
  Keep credentials, actual IPs and hostnames, identifiers that expose the lab, and
  customer data out of evidence. Reference E1, PR #137 for the earlier partial context,
  and the resulting evidence PR.
- [ ] If a prerequisite is missing, record the reason and leave E1 open. If an assertion
  fails, record the exact observable discrepancy and leave E1 open. On a full pass, date
  the result in AGENTS.md §10, tick E1 in the backlog and update the verification summary
  at the next release. Remove the claim when the session ends.

Follow [AGENTS.md §7](../../AGENTS.md#7-security-rules-important) and the shared-lab rules
below. E1 uses the panel and read-only evidence from Proxmox. It requires no host shell.

## 3. How to work here

**Language:** reply to the maintainers in their language (usually Turkish); everything
written to the repository is in English.

**Author:**
- Commits and pull requests go out as the GitHub account **xeanadev**:
  `GIT_AUTHOR_NAME=xeanadev GIT_AUTHOR_EMAIL=73407607+xeanadev@users.noreply.github.com`, and
  the same for `GIT_COMMITTER_*`.
- Open pull requests with `gh` logged in as xeanadev (`gh api user -q .login`).
- Never use another person's name.

**One fix, one pull request:**
- Each bug gets its own branch from `main`, its own Conventional Commit, and a detailed PR
  body: what was seen (with the Proxmox message), the fix, how it was verified, and a short
  security review.
- Do not amend or force-push shared branches; merge `main` into them instead.

**Before a commit:**
- Run `composer ci:check` inside `panel/` and `shellcheck` on changed scripts.
- Locally, image and OpenAPI tests can fail for want of GD/Imagick and built assets; CI is
  authoritative.

**Tests never touch the development database:**
- Run Pest only in a throwaway container with a cleared environment (`env -i`, see
  `.lab/bin/wtest.sh`). Never run `php artisan test` in the running `app` container: it would
  migrate the development MariaDB from scratch and lose the lab's setup.
- Never read or print `.env`.

**Several agents on one machine:**
- The development stack and the lab are shared. Before you change anything on the lab or the
  development panel, write a line into `.lab/CLAIMS.md`: your name, the backlog IDs, the
  time, and what you will touch. Remove it when you are done.
- Work on lab items one agent at a time. Code changes can run in parallel, each in its own
  git worktree.
- The development containers run the code of the main checkout
  (`C:\Users\Administrator\Documents\proxmotion\panel`, bind-mounted). Changing its branch
  changes the running panel; restart the workers afterwards
  (`docker restart proxmotion-dev-worker-1`).

**Recording results:** when an item passes on a real system, strike it through in AGENTS.md
§10 with the date and Proxmox version, tick it in test-backlog.md, and add a line to
Features.md §17 at the next release. Say clearly what was not tested.

**Releases:**
- Update `panel/VERSION`, `deploy/docker/production/.env.example`, the status line of
  `README.md` and `PRODUCT.md`, Features.md §17 and `docs/releases/<version>.md`.
- Merge to `main`, then push the tag `v<version>`; `.github/workflows/release.yml` builds the
  images and the archive and creates the GitHub release.
