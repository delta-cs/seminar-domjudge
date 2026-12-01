#!/bin/sh -eu

# PHP-FPM sizing, applied at every start so the deployment can set it (FPM_MAX_CHILDREN,
# FPM_MEMORY_LIMIT) without rebuilding the image. The pool is static: all workers always run.
php_folder=$(echo "/etc/php/8."?"/")

sed -ri -e "s/^memory_limit.*/memory_limit = ${FPM_MEMORY_LIMIT}/" "$php_folder/fpm/php.ini"
sed --follow-symlinks -ri \
	-e "s/^pm\.max_children = .*$/pm.max_children = ${FPM_MAX_CHILDREN}/" \
	-e "s/^php_admin_value\[memory_limit\].*/php_admin_value[memory_limit] = ${FPM_MEMORY_LIMIT}/" \
	"$php_folder/fpm/pool.d/domjudge.conf"

echo "[ok] PHP-FPM: ${FPM_MAX_CHILDREN} workers, memory limit ${FPM_MEMORY_LIMIT}"; echo
