FROM php:8.2-apache

# 需要的扩展：curl / mbstring（json、session 官方镜像已内置）
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev curl \
    && docker-php-ext-install mbstring \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# 允许 .htaccess（data 目录的拒绝访问规则依赖它）
RUN a2enmod rewrite headers \
    && sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . /var/www/html/

# 入口脚本：把 Apache 端口改为平台注入的 $PORT，并保证 data 可写
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh \
    && chown -R www-data:www-data /var/www/html/data \
    && chmod -R 775 /var/www/html/data

EXPOSE 8080
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
