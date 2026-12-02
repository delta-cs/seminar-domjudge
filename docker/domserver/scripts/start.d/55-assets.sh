#!/bin/sh -eu

# Uploaded logos, team photos and contest banners are kept in the database; DOMjudge serves them from
# webapp/public/images/. Write them there, so a new container has them all. A failure is reported but
# does not stop the container: the images would only be missing.
echo "[..] Writing the uploaded logos, photos and banners from the database"
if runuser -u www-data -- /opt/domjudge/domserver/webapp/bin/console domjudge:assets:restore --no-interaction
then
	echo "[ok] Logos, photos and banners written"; echo
else
	echo "[!!] Could not write the logos, photos and banners from the database"; echo
fi
