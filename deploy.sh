#!/bin/sh
set -eu
site="$HOME/dental.perminov.digital"
cd "$site/app"
test -s dist/index.html
test -s dist/courier-offline.js
test -s vendor/autoload.php
test -s dist/ocr/lang/rus.traineddata.gz
test -d "$site/www"
for file in server/*.php; do php8.5 -l "$file" >/dev/null; done
umask 077
mkdir -p server/private/sessions server/private/pdf server/private/host-backup
php8.5 server/admin.php migrate
if [ ! -e server/private/host-backup/index.php ]; then
    cp "$site/www/index.php" server/private/host-backup/index.php
fi
umask 022
mkdir -p "$site/www/assets"
cp dist/assets/* "$site/www/assets/"
mkdir -p "$site/www/ocr"
cp -R dist/ocr/. "$site/www/ocr/"
install -m 0600 dist/index.html server/private/frontend.next
mv server/private/frontend.next server/private/frontend.html
install -m 0644 server/public-api.php "$site/www/.dental-api.next"
install -m 0644 server/index.php "$site/www/.dental-index.next"
if [ ! -e "$site/www/.user.ini" ]; then
    install -m 0644 server/cad-upload.ini "$site/www/.user.ini"
fi
mv "$site/www/.dental-api.next" "$site/www/api.php"
mv "$site/www/.dental-index.next" "$site/www/index.php"
install -m 0644 dist/courier-offline.js "$site/www/.courier-offline.next"
mv "$site/www/.courier-offline.next" "$site/www/courier-offline.js"
