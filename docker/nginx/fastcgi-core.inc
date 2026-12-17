# FastCGI to core-symfony (PHP-FPM). Every /api/* request goes to the Symfony front
# controller; the original URI (with /api) is kept, the router has the /api prefix.
# nginx does not need the PHP files: SCRIPT_FILENAME is the path inside core-symfony.
include fastcgi_params;
fastcgi_param SCRIPT_FILENAME /var/www/html/public/index.php;
fastcgi_param SCRIPT_NAME /index.php;
fastcgi_param DOCUMENT_ROOT /var/www/html/public;
fastcgi_param REQUEST_URI $request_uri;
fastcgi_param HTTP_X_FORWARDED_FOR $proxy_add_x_forwarded_for;
fastcgi_param HTTP_X_FORWARDED_PROTO $forwarded_proto;
fastcgi_param HTTPS $https if_not_empty;
fastcgi_keep_conn on;
fastcgi_connect_timeout 2s;
fastcgi_read_timeout 35s;
fastcgi_buffers 16 32k;     # the hall plan JSON (~570 KB) stays in memory, not a temp file
fastcgi_buffer_size 32k;
fastcgi_pass core_service;
