#!/usr/bin/env bash
# Builds the site into ./deploy/public_html ready to upload to Hostinger.
set -e
cd "$(dirname "$0")/.."
(cd frontend && npm ci && npm run build)
rm -rf deploy/public_html && mkdir -p deploy/public_html/api
cp -r frontend/dist/. deploy/public_html/
cp -r backend/. deploy/public_html/api/
rm -f deploy/public_html/api/.env.example deploy/public_html/api/schema.sql deploy/public_html/api/dev-router.php deploy/public_html/api/.env deploy/public_html/api/asma.env; rm -rf deploy/public_html/api/_uploads deploy/public_html/api/migrations
echo "Done. Upload the CONTENTS of deploy/public_html to Hostinger public_html/."
