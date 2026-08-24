<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
ordarat_require_installed();
$cfg = settings();
$pwa = pwa_settings();
if (!$pwa['pwa_enabled']) { http_response_code(404); exit; }
$site = (string)($cfg['site_name'] ?? 'Ordarat Restaurant');
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
$data = [
  'name' => $pwa['pwa_app_name'],
  'short_name' => $pwa['pwa_short_name'],
  'description' => $pwa['pwa_description'],
  'lang' => 'ar', 'dir' => 'rtl',
  'id' => './?pwa='.((int)$pwa['pwa_cache_version']),
  'start_url' => './index.php?source=pwa&v='.((int)$pwa['pwa_cache_version']), 'scope' => './',
  'display' => 'standalone', 'orientation' => 'portrait-primary',
  'theme_color' => $pwa['pwa_theme_color'], 'background_color' => $pwa['pwa_background_color'],
  'prefer_related_applications' => false,
  'icons' => [
    ['src'=>(!empty($pwa['pwa_icon']) ? preg_replace('/pwa-icon-512-/','pwa-icon-192-', $pwa['pwa_icon'], 1) : 'assets/icons/icon-192.png'),'sizes'=>'192x192','type'=>'image/png','purpose'=>'any maskable'],
    ['src'=>(!empty($pwa['pwa_icon']) ? $pwa['pwa_icon'] : 'assets/icons/icon-512.png'),'sizes'=>'512x512','type'=>'image/png','purpose'=>'any maskable'],
  ],
  'shortcuts' => [['name'=>'تتبع الطلب','short_name'=>'تتبع الطلب','url'=>'./index.php?source=pwa#track','icons'=>[['src'=>'assets/icons/icon-192.png','sizes'=>'192x192','type'=>'image/png']]]],
];
echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
