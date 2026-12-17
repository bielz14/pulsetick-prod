<?php

// OPcache preloading for prod: set opcache.preload=/var/www/html/config/preload.php
// and opcache.preload_user=www-data (generated after `cache:warmup --env=prod`).
if (file_exists(dirname(__DIR__).'/var/cache/prod/App_KernelProdContainer.preload.php')) {
    require dirname(__DIR__).'/var/cache/prod/App_KernelProdContainer.preload.php';
}
