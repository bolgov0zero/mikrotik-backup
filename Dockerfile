FROM php:8.2-apache

# Устанавливаем системные пакеты
RUN apt-get update && apt-get install -y \
    libssh2-1-dev \
    libssh2-1 \
    cron \
    sqlite3

# SSH2 фиксированной версии из PECL
RUN pecl install ssh2-1.4.1 && docker-php-ext-enable ssh2

# Создаем директории
RUN mkdir -p /var/www/html/backup/bkp /var/www/html/backup/rsc /var/www/html/db

# Настраиваем права
RUN chown -R www-data:www-data /var/www/html/ \
    && chmod -R 755 /var/www/html/

# Включаем модули Apache
RUN a2enmod rewrite

# Запрещаем доступ из веба к базе, бэкапам и логам
COPY apache-security.conf /etc/apache2/conf-available/
RUN a2enconf apache-security

# Копируем ВСЕ файлы приложения
COPY www/ /var/www/html/
COPY version.json /var/www/html/

# Копируем cron задание
COPY cronfile /etc/cron.d/backup-cron
RUN chmod 0644 /etc/cron.d/backup-cron

# Запускаем cron и apache
CMD ["sh", "-c", "printf '%s' \"${TZ:-Europe/Moscow}\" > /etc/app_timezone && cron && apache2-foreground"]
