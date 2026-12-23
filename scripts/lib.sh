# shellcheck shell=bash
# Shared by the scripts that delete or overwrite a site. Use: source "<scripts folder>/lib.sh"

# Stop (exit 64) unless $2 is the name of one site folder directly inside the web root $1.
# An empty name would point rm -rf at the web root itself; "Pete" at the panel.
pete_require_site() {
	local route="$1" name="$2"

	if [[ "$route" != /?* || "$route" == *..* || ! "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_-]*$ ]]; then
		echo "Refusing to continue: web root '$route', site '$name'." >&2
		exit 64
	fi

	case "${name,,}" in
	pete | wwwlog)
		echo "Refusing to continue: '$name' belongs to Pete, not to a site." >&2
		exit 64
		;;
	esac
}

# Read or trim Apache's firewall log: pete_modsec_log print | truncate lines|bytes NUMBER
#
# From Docker stack 1.4 on, the PHP container has a root helper for it, the only thing www-data
# may run with sudo. Older stacks do not have it: there the log itself belongs to www-data.
pete_modsec_log() {
	local helper=/usr/local/sbin/pete-modsec-log log=/var/log/apache2/modsec_audit.log kept

	if [[ -x "$helper" ]]; then
		sudo -n "$helper" "$@"
		return
	fi

	if [[ ! -r "$log" ]]; then
		echo "Pete cannot read $log. Update the Docker stack: Pete Panel → Update shows the command." >&2
		return 1
	fi

	case "$1" in
	print) cat "$log" ;;
	truncate)
		if [[ ! "$3" =~ ^[0-9]{1,10}$ ]]; then
			echo "Not a number: '$3'" >&2
			return 64
		fi
		kept="$(mktemp)"
		if [[ "$2" == bytes ]]; then tail -c "$3" "$log" >"$kept"; else tail -n "$3" "$log" >"$kept"; fi
		cat "$kept" >"$log" # same file: Apache keeps it open
		rm -f -- "$kept"
		;;
	esac
}
