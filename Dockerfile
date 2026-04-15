# Start from a minimal Debian OS image
FROM debian:bookworm-slim

# Prevent interactive prompts during package installation
ENV DEBIAN_FRONTEND=noninteractive

# Update package lists, install Apache, PHP, ffmpeg, and build dependencies for pip/deno
RUN apt-get update && apt-get install -y \
    apache2 \
    php \
    libapache2-mod-php \
    ffmpeg \
    python3-pip \
    curl \
    unzip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Install yt-dlp via pip (using --break-system-packages to bypass Debian 12's PEP 668 restriction)
RUN pip3 install --break-system-packages "yt-dlp[default]"

# Install Deno system-wide
RUN curl -fsSL https://deno.land/x/install/install.sh | DENO_INSTALL=/usr/local sh

# Suppress the "Could not reliably determine the server's fully qualified domain name" warning
RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf

# Set the working directory
WORKDIR /var/www/html

# Remove Debian's default Apache index.html page
RUN rm -f /var/www/html/index.html

# Copy your application files into the container
COPY index.php /var/www/html/

# Ensure Apache owns the files
RUN chown -R www-data:www-data /var/www/html/

# Expose port 80
EXPOSE 80

# By default, Apache runs in the background. We need it to run in the foreground 
# so the Docker container doesn't immediately exit.
CMD ["apachectl", "-D", "FOREGROUND"]
