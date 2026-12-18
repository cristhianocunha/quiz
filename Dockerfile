# Quiz Ao Vivo — PHP + Apache, sem banco de dados.
FROM php:8.3-apache

# Configuração de produção do PHP e do Apache.
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && a2enmod headers
COPY docker/php.ini  /usr/local/etc/php/conf.d/zz-quiz.ini
COPY docker/apache.conf /etc/apache2/conf-enabled/zz-quiz.conf

# Só os arquivos do jogo (veja .dockerignore).
COPY --chown=root:root index.html api.php /var/www/html/
COPY --chown=root:root assets/ /var/www/html/assets/
COPY --chown=root:root quizzes/ /var/www/html/quizzes/

# Salas ficam em /tmp/quiz-ao-vivo-data (efêmero; somem ao recriar o container).
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1/") === false ? 1 : 0);'
