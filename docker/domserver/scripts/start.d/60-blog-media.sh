#!/bin/sh -eu

# Blog images moved from files into the database (blog_media). When the media volume of an older
# version is mounted, import its blog images; the command only does what is left, so this is quick
# once everything is in. A missing image does not stop the container: it is reported, its post keeps
# pointing to the file, and the next start tries again.
MEDIA_BLOG=/opt/domjudge/domserver/webapp/public/media/images/blog

if [ -d "$MEDIA_BLOG" ] && [ -n "$(find "$MEDIA_BLOG" -type f -print -quit)" ]
then
	echo "[..] Importing the blog images into the database"
	if runuser -u www-data -- /opt/domjudge/domserver/webapp/bin/console domjudge:blog:import-media --no-interaction
	then
		echo "[ok] Blog images are in the database"; echo
	else
		echo "[!!] Some blog images could not be imported (see above); their posts still show the files"; echo
	fi
fi
