#!/bin/bash

. .github/jobs/ci_settings.sh

set -euxo pipefail

DIR="$PWD"

export version=$1
unittest=$2
# Optional: a PHPUnit --filter, to split a suite over several jobs.
filter=${3:-}

# Set up
export unit=1

# Add team to admin user
echo "UPDATE user SET teamid = 1 WHERE userid = 1;" | mysql domjudge_test

# Copy the .env.test file, as this is normally not done during
# installation and we need it.
cp webapp/.env.test /opt/domjudge/domserver/webapp/

# We also need the composer.json for PHPunit to detect the correct directory.
cp webapp/composer.json /opt/domjudge/domserver/webapp/

cd /opt/domjudge/domserver

# Run phpunit tests.
set +e
echo "unused:sqlserver:domjudge:domjudge:domjudge:3306" > /opt/domjudge/domserver/etc/dbpasswords.secret
# The image enables pcov by default, which slows every test down; no coverage is collected.
php -dpcov.enabled=0 webapp/bin/phpunit -c webapp/phpunit.xml.dist webapp/tests/$unittest ${filter:+--filter "$filter"} --log-junit ${ARTIFACTS}/unit-tests.xml --colors=never | tee "$ARTIFACTS"/phpunit.out
UNITSUCCESS=${PIPESTATUS[0]}

# Store the unit tests also in the root for the GHA
cp $ARTIFACTS/unit-tests.xml $DIR/unit-tests-${version}-${unittest}.xml

# Make sure the log exists before copy
touch ${DIR}/webapp/var/log/test.log
cp ${DIR}/webapp/var/log/*.log "$ARTIFACTS"/

set -e
if [ $UNITSUCCESS -ne 0 ]; then
    exit 1
fi
