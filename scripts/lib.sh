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
