#!/usr/bin/env bash
# Installs a pinned, checksum-verified WP-CLI phar as `wp` for CI jobs.
#
# Replaces `tools: wp-cli` in shivammathur/setup-php, whose download failed at random
# ("Could not setup wp-cli", exit 127/1). Downloads with retries and exponential backoff,
# verifies the SHA-512 below (a mismatch is fatal, never retried into success), puts the
# phar on PATH as `wp` and runs `wp --info`.
#
# Usage: bash build/ci-install-wp-cli.sh
# Environment:
#   WPCAP_WP_CLI_DIR   install directory (default: $RUNNER_TEMP/wp-cli, else ~/.wp-cli-bin)
#
# In GitHub Actions the directory is appended to $GITHUB_PATH and WPCAP_IT_WP_CLI (used by
# build/ci-install-test.sh and build/ci-multisite-test.sh) to $GITHUB_ENV, so later steps
# use this verified phar instead of downloading their own.
#
# Updating: change WP_CLI_VERSION and WP_CLI_SHA512 together (the .sha512 file next to the
# phar on https://github.com/wp-cli/wp-cli/releases), and WP_CLI_VERSION in
# build/ci-install-test.sh and build/ci-multisite-test.sh.
set -euo pipefail

WP_CLI_VERSION="2.12.0"
WP_CLI_SHA512="be928f6b8ca1e8dfb9d2f4b75a13aa4aee0896f8a9a0a1c45cd5d2c98605e6172e6d014dda2e27f88c98befc16c040cbb2bd1bfa121510ea5cdf5f6a30fe8832"
WP_CLI_URL="https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"

DIR="${WPCAP_WP_CLI_DIR:-${RUNNER_TEMP:-${HOME}}/wp-cli}"
PHAR="${DIR}/wp-cli-${WP_CLI_VERSION}.phar"
mkdir -p "${DIR}"

verify() { echo "${WP_CLI_SHA512}  $1" | sha512sum --check --status; }

if [ -f "${PHAR}" ] && verify "${PHAR}"; then
	echo "WP-CLI ${WP_CLI_VERSION} already present: ${PHAR}"
else
	tmp="${PHAR}.download"
	attempts=6
	delay=2
	for attempt in $(seq 1 "${attempts}"); do
		rm -f "${tmp}"
		if curl -fsSL --connect-timeout 15 --max-time 120 -o "${tmp}" "${WP_CLI_URL}"; then
			if verify "${tmp}"; then
				mv "${tmp}" "${PHAR}"
				break
			fi
			# A complete download with the wrong hash is not a network hiccup.
			echo "::error::WP-CLI ${WP_CLI_VERSION}: SHA-512 mismatch (got $(sha512sum "${tmp}" | cut -d' ' -f1))" >&2
			rm -f "${tmp}"
			exit 1
		fi
		if [ "${attempt}" -eq "${attempts}" ]; then
			echo "::error::WP-CLI ${WP_CLI_VERSION}: download failed after ${attempts} attempts (${WP_CLI_URL})" >&2
			exit 1
		fi
		echo "WP-CLI download attempt ${attempt}/${attempts} failed, retrying in ${delay}s ..." >&2
		sleep "${delay}"
		delay=$(( delay * 2 ))
	done
fi

chmod 0755 "${PHAR}"
ln -sf "${PHAR}" "${DIR}/wp"

if [ -n "${GITHUB_PATH:-}" ]; then
	echo "${DIR}" >> "${GITHUB_PATH}"
fi
if [ -n "${GITHUB_ENV:-}" ]; then
	echo "WPCAP_IT_WP_CLI=${PHAR}" >> "${GITHUB_ENV}"
fi

"${DIR}/wp" --info --allow-root
