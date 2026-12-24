#!/usr/bin/env bash
# Builds installable packages into dist/: yoolab-layout-sync-for-yootheme-pro-<cms>-<version>.zip.
# The WordPress zip installs into its slug folder ("layout-sync" up to 0.3.0), the Joomla one into
# plugins/system/layoutsync.
#
# Usage: bin/build.sh [wordpress|joomla|all] [version]   (default: all, 0.0.0-dev)
#
# The Joomla build also writes layoutsync-joomla-update.xml, Joomla's update feed: attach it to every
# GitHub release, or installed sites never hear about it. Its name never changes: sites on 0.3.0 read it too.
#
# Reproducible: dates and file times come from the last commit and entries are sorted, so the
# same commit gives the same zip bytes.
set -euo pipefail

# zip stores local time: pin the zone so every machine writes the same bytes.
export TZ=UTC

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
target="${1:-all}"
version="${2:-0.0.0-dev}"
dist="$root/dist"
slug=yoolab-layout-sync-for-yootheme-pro
# File times come from the last commit (SOURCE_DATE_EPOCH convention): the same commit gives the
# same bytes, and each release gets new times, so PHP's opcache (which compares mtimes) never keeps
# running the previous version after an update. A tree with uncommitted changes uses "now".
if epoch="$(git -C "$root" log -1 --format=%ct 2>/dev/null)" && [[ -z "$(git -C "$root" status --porcelain 2>/dev/null)" ]]; then
    :
else
    epoch="$(date -u +%s)"
fi
epoch="${SOURCE_DATE_EPOCH:-$epoch}"
date="$(date -u -d "@$epoch" +%Y-%m-%d)"

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]; then
    echo "build: invalid version '$version'" >&2
    exit 2
fi

# stage <cms> <folder> <module...>: copies the plugin files and installs the runtime autoloader.
stage() {
    local cms="$1" folder="$2"
    shift 2
    local dir="$dist/$cms/$folder"

    rm -rf "$dir"
    mkdir -p "$dir/modules"
    for module in "$@"; do
        cp -R "$root/modules/$module" "$dir/modules/"
    done
    cp "$root/composer.json" "$root/composer.lock" "$root/LICENSE" "$root/NOTICE" "$dir/"
    # Entry files (Joomla: manifest, services/, src/), with placeholders filled.
    cp -R "$root/build/$cms/." "$dir/"
    while IFS= read -r -d '' file; do
        sed -i -e "s/{{VERSION}}/$version/g" -e "s/{{DATE}}/$date/g" "$file"
    done < <(grep -rlZ '{{VERSION}}\|{{DATE}}' "$dir" --include='*.php' --include='*.xml' || true)

    # No runtime dependencies: this only writes vendor/autoload.php for the plugin's classes.
    # The root version is pinned: Composer would otherwise record the branch or tag name, and the
    # same commit would give different bytes on a branch and on its tag. Without our suffix: Composer
    # refuses unknown ones such as "-ci".
    (cd "$dir" && COMPOSER_ROOT_VERSION="${version%%-*}" taskset -c 0-7 composer install --no-dev --no-plugins --no-scripts \
        --optimize-autoloader --classmap-authoritative --no-interaction --quiet)
    rm "$dir/composer.json" "$dir/composer.lock"

    local zip="$dist/$slug-$cms-$version.zip"
    rm -f "$zip"
    find "$dir" -exec touch -h -d "@$epoch" {} +
    (cd "$dist/$cms" && find "$folder" -print | LC_ALL=C sort | zip -qX "$zip" -@)
    echo "build: $dist/$slug-$cms-$version.zip"
}

# update_xml: the feed the manifest's <updateservers> points to. Minimums match build/joomla/script.php,
# which also checks the patch versions (5.4.12 / 6.2.2) that the feed cannot express.
update_xml() {
    local zip="$slug-joomla-$version.zip"
    local repo="https://github.com/yoolab-dev/$slug/releases"
    local sha
    sha="$(sha512sum "$dist/$zip" | cut -d' ' -f1)"
    cat >"$dist/layoutsync-joomla-update.xml" <<XML
<?xml version="1.0" encoding="utf-8"?>
<updates>
    <update>
        <name>System - Yoolab Layout Sync for YOOtheme Pro</name>
        <description>Yoolab Layout Sync for YOOtheme Pro $version</description>
        <element>layoutsync</element>
        <type>plugin</type>
        <folder>system</folder>
        <client>site</client>
        <version>$version</version>
        <infourl title="Release notes">$repo/tag/v$version</infourl>
        <downloads>
            <downloadurl type="full" format="zip">$repo/download/v$version/$zip</downloadurl>
        </downloads>
        <sha512>$sha</sha512>
        <targetplatform name="joomla" version="(5\.4|6\.\d)"/>
        <php_minimum>8.3</php_minimum>
    </update>
</updates>
XML
    echo "build: $dist/layoutsync-joomla-update.xml"
}

case "$target" in
    wordpress) stage wordpress "$slug" layoutsync layoutsync-wordpress ;;
    joomla)
        stage joomla layoutsync layoutsync layoutsync-joomla
        update_xml
        ;;
    all)
        stage wordpress "$slug" layoutsync layoutsync-wordpress
        stage joomla layoutsync layoutsync layoutsync-joomla
        update_xml
        (cd "$dist" && sha256sum "$slug-wordpress-$version.zip" "$slug-joomla-$version.zip" layoutsync-joomla-update.xml > SHA256SUMS)
        echo "build: $dist/SHA256SUMS"
        ;;
    *)
        echo "build: unknown target '$target' (wordpress|joomla|all)" >&2
        exit 2
        ;;
esac
