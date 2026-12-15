# Browser-test targets for this module, sourced by the shared runner
# (~/Sites/0_ss-mods-maintenance/tools/browser/run.sh) and by .github/workflows/browser-tests.yml.
# Plain bash assignments only. CI tests only the targets with an empty SS<n>_SRC_REF (= this
# checkout).
# Ports are assigned in ~/Sites/0_ss-mods-maintenance/tools/browser/PORTS.md; take new ones there.

BROWSER_PACKAGE="restruct/silverstripe-webp-images"
BROWSER_TARGETS="ss5 ss6"

# main (3.x) requires framework ^5.3 || ^6 and is the only maintained line, so it serves both majors.
SS5_RECIPE="^5"
SS5_PHP="8.3"
SS5_PORT="8911"
SS5_SRC_REF=""

SS6_RECIPE="^6"
SS6_PHP="8.3"
SS6_PORT="8912"
SS6_SRC_REF=""

# SignedPicture signs through restruct/silverstripe-signed-asset-urls (a suggestion, not a
# dependency), so the hosts install it; the spec compares it with the unsigned Picture.
SS5_EXTRA_REQUIRE="restruct/silverstripe-signed-asset-urls:^1.4"
SS6_EXTRA_REQUIRE="restruct/silverstripe-signed-asset-urls:^1.4"
BROWSER_ENV="ASSET_SIGNING_SECRET=browser-test-only-0123456789abcdef0123456789abcdef"
