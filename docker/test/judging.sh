#!/bin/bash
# End-to-end judging test of a domserver and a judgehost image.
#
#   docker/test/judging.sh <domserver image> <judgehost image>
#
# Starts MySQL, the domserver and one judgehost (run like docker/deployment/compose.yml.template:
# not privileged, CAP_SYS_ADMIN, the host's cgroups read-only), sets the languages up as the
# seminar uses them in production (languages/ holds production's run scripts where they differ
# from DOMjudge's defaults), submits a "Hello world!" in every language and checks that each
# one is judged correct by the judgedaemon, through runguard, in the judging chroot.
#
# JUDGEHOST_OPTS replaces the judgehost's docker run options, e.g. on a cgroup v1 host, where the
# read-only cgroup mount of production cannot work:
#   JUDGEHOST_OPTS="--privileged -v /sys/fs/cgroup:/sys/fs/cgroup" docker/test/judging.sh ...

set -euo pipefail

DOMSERVER=$1
JUDGEHOST=$2
cd "$(dirname "$0")"
TEST_DIR=$(pwd)
SAMPLES=$(git rev-parse --show-toplevel)/example_problems/hello/submissions/accepted

# Language (external id), the submission for it and, where the language needs one, its entry point. Kotlin is not offered to the students,
# but it is installed in the chroot and the most likely to break with a new Java.
SUBMISSIONS=(
	"c:$SAMPLES/test-hello.c"
	"cpp:$SAMPLES/test-hello.cc"
	"csharp-dotnet:$SAMPLES/test-hello.cs"
	"go:$TEST_DIR/languages/test-hello.go"
	"java:$SAMPLES/test-hello.java"
	"javascript:$SAMPLES/test-hello.js"
	"kotlin:$SAMPLES/test-hello.kt:Test_helloKt"
	"lua:$SAMPLES/test-hello.lua"
	"python3:$SAMPLES/test-hello.py"
	"rust:$SAMPLES/test-hello.rs"
)

N=seminar-judging-$$
cleanup() {
	if [ "${KEEP:-0}" = 0 ]; then
		docker rm -f "$N-judgehost" "$N-domserver" "$N-db" >/dev/null 2>&1 || true
		docker network rm "$N" >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

echo "[..] Starting MySQL and the domserver"
docker network create "$N" >/dev/null
docker run -d --name "$N-db" --network "$N" --network-alias mariadb \
	-e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=domjudge -e MYSQL_USER=domjudge -e MYSQL_PASSWORD=domjudge \
	mysql:8.4.13 --max-connections=1000 >/dev/null
docker run -d --name "$N-domserver" --network "$N" --network-alias domserver \
	-e MYSQL_HOST=mariadb -e MYSQL_ROOT_PASSWORD=root -e MYSQL_PASSWORD=domjudge "$DOMSERVER" >/dev/null
status=starting
for _ in $(seq 1 90); do
	status=$(docker inspect -f '{{.State.Health.Status}}' "$N-domserver")
	[ "$status" = healthy ] && break
	sleep 5
done
[ "$status" = healthy ] || { docker logs "$N-domserver" 2>&1 | tail -30; echo "[!!] The domserver did not become healthy" >&2; exit 1; }

ADMIN_PASSWORD=$(docker exec "$N-domserver" cat /opt/domjudge/domserver/etc/initial_admin_password.secret)
JUDGEHOST_PASSWORD=$(docker exec "$N-domserver" awk '!/^#/ && NF { print $4; exit }' /opt/domjudge/domserver/etc/restapi.secret)
api() { docker exec "$N-domserver" curl -fsS -u "admin:$ADMIN_PASSWORD" "$@"; }
sql() { docker exec "$N-db" mysql -uroot -proot domjudge -N -e "$1" 2>/dev/null; }
API=http://localhost/api/v4

echo "[..] Setting the languages up as in production"
# Go and C# (.NET) are not among DOMjudge's default languages.
sql "INSERT IGNORE INTO executable (execid, description, type) VALUES ('go', 'go', 'compile'), ('csharp-dotnet', 'csharp-dotnet', 'compile');
     INSERT IGNORE INTO language (langid, externalid, name, extensions, require_entry_point, allow_submit, allow_judge,
                                  time_factor, compile_script, filter_compiler_files)
     VALUES ('go', 'go', 'Go', '[\"go\"]', 0, 1, 1, 1, 'go', 1),
            ('csharp-dotnet', 'csharp-dotnet', 'C# .Net', '[\"cs\",\"csharp\"]', 0, 1, 1, 1, 'csharp-dotnet', 1);"
docker exec "$N-domserver" mkdir -p /tmp/judging
upload_executable() { # <langid> <directory with the run script>
	local zip
	zip=$(mktemp --suffix=.zip)
	python3 -I - "$2/run" "$zip" <<-'EOF'
		import sys, zipfile
		info = zipfile.ZipInfo('run')
		info.external_attr = 0o100755 << 16
		info.create_system = 3
		with zipfile.ZipFile(sys.argv[2], 'w') as z, open(sys.argv[1], 'rb') as f:
		    z.writestr(info, f.read())
	EOF
	docker cp "$zip" "$N-domserver:/tmp/judging/$1.zip" >/dev/null
	rm -f "$zip"
	api -o /dev/null -F "executable=@/tmp/judging/$1.zip" "$API/languages/$1/executable"
}
upload_executable go languages/go
upload_executable csharp-dotnet "$(git rev-parse --show-toplevel)/sql/files/defaultdata/csharp-dotnet"
upload_executable cpp languages/cpp
upload_executable py3 languages/py3
upload_executable js languages/js
languages=$(printf '%s\n' "${SUBMISSIONS[@]}" | cut -d: -f1 | python3 -I -c 'import json,sys; print(json.dumps([{"id": l.strip()} for l in sys.stdin]))')
docker exec -i "$N-domserver" sh -c 'cat > /tmp/judging/languages.json' <<< "$languages"
api -o /dev/null -F "json=@/tmp/judging/languages.json" "$API/languages"

echo "[..] Starting the judgehost"
# shellcheck disable=SC2086 # the options are split on purpose
docker run -d --name "$N-judgehost" --network "$N" --hostname judgehost-test \
	${JUDGEHOST_OPTS:---security-opt apparmor=unconfined --cap-add CAP_SYS_ADMIN -v /sys/fs/cgroup:/sys/fs/cgroup:ro} \
	-e DOMSERVER_BASEURL=http://domserver/ -e JUDGEDAEMON_PASSWORD="$JUDGEHOST_PASSWORD" -e DAEMON_ID=1 \
	"$JUDGEHOST" >/dev/null

echo "[..] Submitting"
# The first regular team (not the hidden system team).
team=$(api "$API/contests/demo/teams" | python3 -I -c 'import json,sys; print(next(t["id"] for t in json.load(sys.stdin) if not t["hidden"]))')
declare -A submitted
for entry in "${SUBMISSIONS[@]}"; do
	IFS=: read -r lang file entry_point <<< "$entry"
	docker cp "$file" "$N-domserver:/tmp/judging/" >/dev/null
	response=$(docker exec "$N-domserver" curl -sS -u "admin:$ADMIN_PASSWORD" -F problem_id=hello -F language_id="$lang" \
		-F team_id="$team" -F "code[]=@/tmp/judging/$(basename "$file")" ${entry_point:+-F "entry_point=$entry_point"} \
		"$API/contests/demo/submissions")
	id=$(python3 -I -c 'import json,sys; print(json.loads(sys.argv[1]).get("id", ""))' "$response")
	[ -n "$id" ] || { echo "[!!] Submitting $lang failed: $response" >&2; exit 1; }
	submitted[$id]=$lang
done

echo "[..] Waiting for the verdicts"
verdicts=
for _ in $(seq 1 120); do
	verdicts=$(api "$API/contests/demo/judgements?strict=false" | python3 -I -c '
import json, sys
ids = set(sys.argv[1].split())
latest = {}
for j in json.load(sys.stdin):
    if j["submission_id"] in ids and j.get("valid", True):
        latest[j["submission_id"]] = j["judgement_type_id"]
print(" ".join(f"{s}={latest.get(s) or chr(45)}" for s in sorted(ids)))' "${!submitted[*]}")
	case " $verdicts" in *=-*) sleep 5 ;; *) break ;; esac
done

failed=0
for pair in $verdicts; do
	id=${pair%%=*}; verdict=${pair#*=}
	printf '  %-14s %s\n' "${submitted[$id]}" "$verdict"
	[ "$verdict" = AC ] || failed=1
done
if [ "$failed" = 1 ]; then
	echo "[!!] Not every language was judged correct; the judgehost log:" >&2
	docker logs "$N-judgehost" 2>&1 | tail -60 >&2
	exit 1
fi
echo "[ok] Every language was judged correct"
