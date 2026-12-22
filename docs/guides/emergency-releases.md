# Emergency releases

1. Start a private fix branch at the last published tag for the affected
   channel. Follow [SECURITY.md](../../SECURITY.md) for disclosure. Keep
   unrelated changes out. If the tag predates inventory signing, bring the
   release tooling forward first.
2. In the maintainer checkout, raise only the affected dependency to the
   fixed version. For PHP use a targeted `composer update vendor/package`
   in `panel/` after adjusting its constraint if needed. For the proxy use
   `npm install ws@<fixed-version>` in `deploy/console-proxy/` for a ws fix.
   Review the manifest and lock diff, including transitive changes. Run CI
   and check the production inventory against OSV. Never do this on a host.
3. Pick a newer patch or channel prerelease. Update `panel/VERSION`,
   `PROXMOTION_VERSION` in `deploy/docker/production/.env.example`, the README
   status and PRODUCT version. Add `docs/releases/<version>.md` with affected
   versions, advisory IDs, the fix and any operator steps.
4. Confirm the trusted release key is configured as `RELEASE_SIGNING_KEY`.
   After review, tag the approved commit `v<version>` and push that tag.
   [Release](../../.github/workflows/release.yml) checks the version, publishes
   four GHCR images and creates the GitHub release. A hyphenated version is
   a prerelease. Verify the archive, its SHA-256 file, `components.json` and
   `images.json` each have a valid `.sig` under the trusted key and namespace
   `proxmotion-release`. Confirm `install.sh` is attached. Stop on any signing
   failure and investigate before announcing availability.
5. On a disposable prior installation, use **Updates → Check for updates**.
   Eligible administrators should see **Fixed in** and **Review upgrade** when
   OSV confirms the fix. The native agent still needs a trusted signed plan,
   all checks, backup, typed target and password. The updater of a Compose install
   does, too. Without it, Compose administrators use the displayed host commands. Check history and run the component check
   again after upgrading. Announce the verified release and merge the fix
   back to the development branch.
