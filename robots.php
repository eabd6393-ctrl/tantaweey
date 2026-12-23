<?php
require_once __DIR__.'/config/app.php';header('Content-Type: text/plain; charset=UTF-8');echo "User-agent: *\nDisallow: /admin/\nDisallow: /upload.php\nDisallow: /dashboard.php\nDisallow: /exam.php\nDisallow: /exam-result.php\nDisallow: /file.php\nDisallow: /auth/\n";if(envv('APP_URL')!=='')echo 'Sitemap: ',rtrim(envv('APP_URL'),'/'),"/sitemap.xml\n";
