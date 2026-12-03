#!/bin/bash
# Host rclone setups for the official-install scenarios. They move the runner's rclone aside, so only on CI; `restore` undoes all.
set -e
if [ "$GITHUB_ACTIONS" != true ] || [ -z "$CI" ]; then
	echo "$0 replaces the host rclone: only on GitHub Actions" >&2
	exit 1
fi
keep=/var/tmp/bh-site-command-rclone
# Rewritten in place: /etc/hosts may be a mount that sed -i can't rename over.
unblock() {
	sed '/# bh-site-command-rclone$/d' /etc/hosts > "$keep.hosts"
	cat "$keep.hosts" > /etc/hosts
	rm -f "$keep.hosts"
}
case $1 in
# A snap of the current release in /snap/bin; the fake `snap` in $keep/bin removes it.
snap)
	mkdir -p "$keep/bin" /snap/bin
	mv /usr/bin/rclone "$keep/rclone"
	printf '#!/bin/sh\nexec %s/rclone "$@"\n' "$keep" > /snap/bin/rclone
	printf '#!/bin/sh\n[ "$*" = "remove rclone" ] && rm /snap/bin/rclone\n' > "$keep/bin/snap"
	chmod 755 /snap/bin/rclone "$keep/bin/snap"
	;;
# The distro package's /usr/bin/rclone behind an older unpackaged copy in /usr/local/bin.
packaged-behind-old-copy)
	mkdir -p "$keep"
	mv /usr/bin/rclone "$keep/rclone"
	apt-get update -qq
	DEBIAN_FRONTEND=noninteractive apt-get install -y -qq rclone > /dev/null
	printf '#!/bin/sh\ncase "$1" in version|--version) echo "rclone v1.63.1"; exit ;; esac\nexec %s/rclone "$@"\n' "$keep" > /usr/local/bin/rclone
	chmod 755 /usr/local/bin/rclone
	;;
block-downloads) echo '127.0.0.1 downloads.rclone.org # bh-site-command-rclone' >> /etc/hosts ;;
unblock-downloads) unblock ;;
# Only after a setup above, which created $keep.
restore)
	unblock
	[ -d "$keep" ] || exit 0
	rm -f /snap/bin/rclone /usr/local/bin/rclone
	dpkg -r rclone > /dev/null 2>&1 || true
	if [ -f "$keep/rclone" ]; then
		mv -f "$keep/rclone" /usr/bin/rclone
	fi
	rm -rf "$keep"
	;;
*) exit 64 ;;
esac
