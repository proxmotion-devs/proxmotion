# Agent handoff: where testing stands and how to continue

Written on 2026-12-16 at release **1.0.3**, when work moved from Claude Code to other agents
(Gemini CLI, Codex) and people on the same workstation. It is the starting point for anyone
who picks up real-system testing without the history of earlier conversations. Keep it
current: update the *State* and *Next* sections whenever you finish or start a group.

- Rules, architecture and commands: [AGENTS.md](../../AGENTS.md). Read it first.
- Every open check, with an ID: [test-backlog.md](test-backlog.md).
- What is verified on real systems: [AGENTS.md §10](../../AGENTS.md#not-yet-verified-against-real-systems)
  and [Features.md §17](../wiki/Features.md).
- The test lab of the maintainers' workstation is described in a **local, uncommitted** file,
  `.lab/LAB.md`. It holds real addresses, so it must never be committed (AGENTS.md §7 rule 12).
  If it does not exist on your machine, you have no lab; work with faked tests only.

## 1. State at 1.0.3

**Released:** `v1.0.3` on `main` (notes in [docs/releases/1.0.3.md](../releases/1.0.3.md)).
No pull request of the lab work is open.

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

The IDs refer to [test-backlog.md](test-backlog.md). Section 2 of the backlog was written for
0.1.9-rc.2; some of its items were covered by later lab runs without being ticked there.
Search AGENTS.md §10 for the feature before you run one again, and tick what you find covered.

1. **No preparation needed** (lab as it is):
   - backlog §2 (new features: E, D, N, T, A, K, R items);
   - §3 regression G1–G16;
   - §6 topology T10–T17 (`remote_migrate` offline and on ZFS, linked clones on Ceph, disk
     moves on shared storage and of a stopped server);
   - §8 networking NW1–NW6, §10 Linux and FreeBSD L1–L10 (FreeBSD ISO path), §11 recipes
     R1–R6 (certbot);
   - §12 backups B1–B7, §13 dashboard U1–U6, §17 S2 (24-hour scheduler run) and S4
     (dashboard with 50 Proxmox tasks).
2. **Small preparation:**
   - Proxmox Backup Server with a pool-limited token (B-items);
   - PowerDNS PTR right after creation;
   - native upgrade with `sudo proxmotion upgrade` from 1.0.2 to 1.0.3, Let's Encrypt and the
     console through TLS (I1–I7);
   - Reverb over `wss://` with 2FA;
   - IPv6 V1–V7 (needs an IPv6 block on the lab).
3. **Windows, last** (the maintainers want it done last): M1–M7 on the Server 2022 template.
4. **Needs systems or decisions the maintainers must provide:**
   - WHMCS W1–W11 (a real WHMCS 8/9; this decides production readiness);
   - WISECP P1–P6;
   - a real mail provider (H1);
   - MariaDB 10.11 and MySQL 8 with existing data (DB1–DB3);
   - public GHCR images for the Docker path;
   - arm64 and CloudLinux hardware or licences.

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
