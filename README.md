# PHP Folder Gallery

A photo gallery in a single PHP file. Copy `index.php` into a folder of pictures on your web server and every subfolder becomes a gallery. There's no database and no build step.

## Features

- **Alphabetical index.** A bar of buttons for 0-9, A–Z and # lists the galleries whose names start with each letter. Case and accents are ignored, so "Árboles" is listed under A. The bar, with ★ Favorites and Recent, appears on every page and stays at the top of the screen while you scroll. On phones it's a single row you swipe sideways.
- **Nested galleries.** Subfolders can be nested to any depth. Each page shows breadcrumb navigation such as `Gallery › V › Viajes › 2024 › Playa`.
- **Thumbnails in each image's real shape.** Thumbnails keep the image's aspect ratio and are laid out in justified rows. Thumbnails are generated automatically and cached, and photos that phones store rotated are shown the right way up.
- **Full-size viewer.** Includes keyboard navigation: ← → to move, Esc to close, F to add or remove a favorite.
- **Recent galleries.** A *Recent* button lists the most recently added or updated galleries, newest first. A gallery's date is its folder's date, the one `ls -l` shows. It changes when the folder is created and whenever pictures are added to it or removed from it, so adding pictures to an old gallery brings it back to the top.
- **Profiles and favorites.** Each visitor picks a name, with no password, and can star whole galleries or single pictures. Each profile has its own ★ Favorites page.
- **Administration page.** Lets you manage profiles and thumbnails (create missing, recreate all, delete all). Thumbnails can also be managed from the command line.
- **Light and dark mode.** It follows the visitor's system setting and works on phones.

## Requirements

- A web server with PHP **7.4 or newer** (PHP 8.x recommended). This guide covers Apache and nginx.
- PHP extensions:

| Extension  | Needed for                                    | If it's missing                                    |
|------------|-----------------------------------------------|----------------------------------------------------|
| `gd`       | Creating thumbnails                           | Original images are shown scaled down (slow pages) |
| `exif`     | Showing rotated phone photos the right way up | Some phone photos appear sideways                  |
| `intl`     | Sorting and grouping names with accents       | A built-in fallback handles common accents         |
| `mbstring` | Profile names and initials with accents       | A basic fallback is used                           |

To see which extensions are active, run `php -m`.

## How it works

```
photos/                 ← the folder you publish
├── index.php           ← the whole application
├── Viajes/             ← a gallery
│   ├── portada.jpg
│   └── 2024/           ← a gallery inside a gallery
│       └── Playa/
├── Árboles/
├── .thumbs/            ← thumbnail cache (created automatically)
└── .gallery-data/      ← profiles and favorites (created automatically)
```

- Supported image types: jpg, jpeg, png, gif, webp and bmp.
- Images placed directly next to `index.php` are not shown. Only subfolders are galleries.
- Folders whose names start with a dot are hidden.
- The web server must be able to **read** every folder and image.
- The web server must be able to **write** to `.thumbs` and `.gallery-data`. Each setup section below covers this.

## Quick test (no web server needed)

```bash
cd /path/to/photos
php -S 0.0.0.0:8000
```

Open `http://localhost:8000`. PHP's built-in server is fine for trying the gallery, but don't use it as a permanent server.

---

## Installation

The steps are the same everywhere:

1. Install the web server and PHP.
2. Copy `index.php` into your photos folder, which must be inside the web root.
3. Give the web server write access to the two data folders.
4. Optionally, add the web server configuration from [Web server configuration](#web-server-configuration).

In the commands below, the gallery lives in a folder called `gallery` inside the web root. Change the paths to match your setup.

Each distribution uses its own default web root and web server user:

| Distribution     | Web root (Apache) | Web root (nginx)        | Web server user                   |
|------------------|-------------------|-------------------------|-----------------------------------|
| Fedora           | `/var/www/html`   | `/usr/share/nginx/html` | `apache` (also for nginx + PHP-FPM) |
| Ubuntu / Debian  | `/var/www/html`   | `/var/www/html`         | `www-data`                        |
| Arch Linux       | `/srv/http`       | `/usr/share/nginx/html` | `http`                            |

### Fedora

**Apache**

```bash
sudo dnf install httpd php php-gd php-intl php-mbstring
sudo systemctl enable --now php-fpm httpd
sudo firewall-cmd --permanent --add-service=http && sudo firewall-cmd --reload
```

Fedora's Apache runs PHP through PHP-FPM, so both services need to be running.

**nginx**

```bash
sudo dnf install nginx php-fpm php-gd php-intl php-mbstring
sudo systemctl enable --now php-fpm nginx
sudo firewall-cmd --permanent --add-service=http && sudo firewall-cmd --reload
```

Fedora's nginx package already sends PHP requests to PHP-FPM. That PHP-FPM runs as the `apache` user, so use `apache` as the owner in the next step even though the web server is nginx.

**Copy the gallery and set permissions** (use `/usr/share/nginx/html` instead of `/var/www/html` for nginx):

```bash
sudo mkdir -p /var/www/html/gallery
sudo cp index.php /var/www/html/gallery/
# copy or move your photo folders into /var/www/html/gallery/
cd /var/www/html/gallery
sudo mkdir -p .thumbs .gallery-data
sudo chown apache: .thumbs .gallery-data
```

**SELinux.** Fedora has SELinux enabled, and by default it doesn't let the web server write anywhere. Without this step, thumbnails aren't saved, so they're recreated on every visit, and favorites can't be saved at all.

```bash
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/html/gallery/\.thumbs(/.*)?"
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www/html/gallery/\.gallery-data(/.*)?"
sudo restorecon -Rv /var/www/html/gallery
```

If your photos are stored outside the web root, for example on another disk, they also need read access:

```bash
sudo semanage fcontext -a -t httpd_sys_content_t "/srv/photos(/.*)?"
sudo restorecon -Rv /srv/photos
```

### Ubuntu (and Debian)

**Apache**

```bash
sudo apt install apache2 libapache2-mod-php php-gd php-intl php-mbstring
```

`exif` is already part of the standard PHP package on Ubuntu, so it doesn't need installing.

**nginx**

```bash
sudo apt install nginx php-fpm php-gd php-intl php-mbstring
ls /run/php/            # shows the PHP-FPM socket, e.g. php8.3-fpm.sock
```

Write down the socket name. You'll need it for the nginx configuration.

**Copy the gallery and set permissions:**

```bash
sudo mkdir -p /var/www/html/gallery
sudo cp index.php /var/www/html/gallery/
# copy or move your photo folders into /var/www/html/gallery/
cd /var/www/html/gallery
sudo mkdir -p .thumbs .gallery-data
sudo chown www-data: .thumbs .gallery-data
```

Ubuntu uses AppArmor rather than SELinux, and the default setup needs no extra steps.

### Arch Linux

**Install**

```bash
# Apache:
sudo pacman -S apache php php-apache php-gd php-intl
# nginx:
sudo pacman -S nginx php-fpm php-gd php-intl
```

**Enable the PHP extensions.** Arch installs extensions but doesn't turn them on. Edit `/etc/php/php.ini` and remove the `;` at the start of these lines:

```ini
extension=exif
extension=gd
extension=intl
```

Check with `php -m` that `gd`, `exif`, `intl` and `mbstring` are listed.

**Apache with PHP (mod_php).** Edit `/etc/httpd/conf/httpd.conf`:

```apache
# change the MPM: comment out the first line, uncomment the second
#LoadModule mpm_event_module modules/mod_mpm_event.so
LoadModule mpm_prefork_module modules/mod_mpm_prefork.so

# add at the end of the LoadModule list
LoadModule php_module modules/libphp.so
AddHandler php-script .php

# add at the end of the file
Include conf/extra/php_module.conf
```

Then run:

```bash
sudo systemctl enable --now httpd
```

**nginx with PHP-FPM.** PHP-FPM listens on `/run/php-fpm/php-fpm.sock` and runs as the `http` user. Add the nginx configuration from below to `/etc/nginx/nginx.conf`, then run:

```bash
sudo systemctl enable --now php-fpm nginx
```

**Copy the gallery and set permissions** (use `/usr/share/nginx/html` instead of `/srv/http` for nginx):

```bash
sudo mkdir -p /srv/http/gallery
sudo cp index.php /srv/http/gallery/
# copy or move your photo folders into /srv/http/gallery/
cd /srv/http/gallery
sudo mkdir -p .thumbs .gallery-data
sudo chown http: .thumbs .gallery-data
```

---

## Web server configuration

The gallery works without any extra configuration. These settings are recommended because they:

- make `index.php` the default page,
- turn off automatic folder listings, and
- block direct access to the two data folders.

The data files can't be read through a browser anyway; blocking the folders adds a second layer of protection.

### Apache

Create a configuration file. Its location depends on the distribution:

- Fedora: `/etc/httpd/conf.d/gallery.conf`
- Ubuntu: `/etc/apache2/conf-available/gallery.conf`
- Arch: `/etc/httpd/conf/extra/gallery.conf`

Put this in it, adjusting the path:

```apache
<Directory "/var/www/html/gallery">
    DirectoryIndex index.php
    Options -Indexes +FollowSymLinks
    Require all granted
</Directory>

<DirectoryMatch "^/var/www/html/gallery/\.(thumbs|gallery-data)">
    Require all denied
</DirectoryMatch>
```

Activate it:

- **Fedora:** `sudo systemctl reload httpd`
- **Ubuntu:** `sudo a2enconf gallery && sudo systemctl reload apache2`
- **Arch:** add `Include conf/extra/gallery.conf` to the end of `httpd.conf`, then `sudo systemctl reload httpd`

**Photos stored outside the web root.** Put `index.php` in the photos folder and add an alias, for example for `/srv/photos` served at `/photos/`:

```apache
Alias /photos /srv/photos
<Directory "/srv/photos">
    DirectoryIndex index.php
    Options -Indexes +FollowSymLinks
    Require all granted
</Directory>
```

### nginx

Add these blocks inside your `server { ... }` block, after the existing `root` line. On Ubuntu that's in `/etc/nginx/sites-available/default`. On Fedora and Arch, use a file in `/etc/nginx/conf.d/` or `/etc/nginx/nginx.conf`.

```nginx
location /gallery/ {
    index index.php;
    try_files $uri $uri/ =404;
}

# block the data folders (keep this above the PHP block)
location ~ ^/gallery/\.(thumbs|gallery-data)(/|$) {
    deny all;
}
```

PHP also needs to be handled. **Fedora** already does this by default, as long as the server block contains `include /etc/nginx/default.d/*.conf;`, which the default one does. On **Ubuntu** and **Arch**, add this block if your server block doesn't already handle `.php` files:

```nginx
location ~ \.php$ {
    try_files $uri =404;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    # Ubuntu (use the socket name you found earlier):
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    # Arch:
    # fastcgi_pass unix:/run/php-fpm/php-fpm.sock;
}
```

Check the configuration and reload:

```bash
sudo nginx -t && sudo systemctl reload nginx
```

**Photos stored outside the web root.** The simplest approach is a separate `server` block whose `root` is the photos folder, for example `root /srv/photos;`. Put `index.php` in that folder, and use the same location blocks with `/gallery/` replaced by `/`.

---

## Settings

All settings are at the top of `index.php`:

| Setting          | Default           | Meaning                                                                    |
|------------------|-------------------|----------------------------------------------------------------------------|
| `PAGE_TITLE`     | `'Gallery'`       | Title on the main page and in the breadcrumbs                              |
| `ADMIN_PASSWORD` | `''`              | Password for the administration page. **Empty disables the page**          |
| `THUMB_SIZE`     | `240`             | Height in pixels of generated thumbnails                                   |
| `ROW_HEIGHT`     | `180`             | Target height in pixels of each row of thumbnails (smaller on phones)      |
| `ROW_STRETCH`    | `1.35`            | How much taller than `ROW_HEIGHT` a row may grow to fill the page width    |
| `IMAGE_EXTS`     | jpg, jpeg, png, gif, webp, bmp | File extensions treated as images                           |
| `COVER_DEPTH`    | `3`               | How many levels deep to look for a cover image for a folder card           |
| `COVER_BUDGET`   | `40`              | Maximum folders examined when looking for a cover image                    |
| `RECENT_COUNT`   | `24`              | How many galleries the *Recent* page shows                                 |
| `BATCH_SECONDS`  | `5`               | Seconds of work per request when the admin page builds thumbnails          |
| `THUMB_DIR`      | `'.thumbs'`       | Name of the thumbnail cache folder                                         |
| `DATA_DIR`       | `'.gallery-data'` | Name of the folder for profiles and favorites                              |

Keep a dot at the start of `THUMB_DIR` and `DATA_DIR`, so they don't show up as galleries.

## Administration

1. Set a password in `index.php`:

   ```php
   const ADMIN_PASSWORD = 'choose-a-good-password';
   ```

2. Open `index.php?admin`, for example `http://your-server/gallery/?admin`, and log in.

**Profiles**

- Add, rename and delete profiles. Deleting a profile also deletes its favorites.
- As long as no profiles exist, the gallery has no favorites and no profile picker.
- Once at least one exists, visitors are asked "Who's browsing?" on their first visit. They can also choose "Browse without a profile".
- Profiles have no passwords. They only keep each person's favorites apart, and anyone can pick any name.

**Thumbnails**

- Shows how many thumbnails exist, are missing, or are obsolete. Obsolete thumbnails belong to images that were deleted, renamed, moved or edited; an edited image gets a new thumbnail and leaves the old one behind.
- *Create missing*, *Recreate all* and *Delete all* run in short batches with a progress bar, so large collections don't hit the server's time limit.
- *Delete obsolete thumbnails* cleans up the cache: it removes only the obsolete thumbnails and keeps every one that is still in use. Run it after deleting or reorganizing photos.
- Thumbnails are also created automatically the first time each picture is viewed, so this is only needed to prepare everything in advance or to clean up.

### Command line

From the gallery folder:

```bash
php index.php thumbs:status     # counts of images, thumbnails, missing and obsolete files
php index.php thumbs:missing    # create only the missing thumbnails
php index.php thumbs:clean      # delete only obsolete thumbnails
php index.php thumbs:all        # delete and recreate every thumbnail
php index.php thumbs:delete     # delete all thumbnails
```

Run these as the web server user so the files get the right owner, for example:

```bash
sudo -u www-data php index.php thumbs:missing   # Ubuntu
sudo -u apache   php index.php thumbs:missing   # Fedora
sudo -u http     php index.php thumbs:missing   # Arch
```

## Updating

1. Note your `ADMIN_PASSWORD` and any other settings you changed.
2. Replace `index.php` with the new version.
3. Put your settings back.

The `.thumbs` and `.gallery-data` folders are kept as they are.

## Backups

Your photos are untouched, so back them up as usual. The only data the gallery creates that's worth keeping is `.gallery-data/`, which holds profiles and favorites. `.thumbs/` can always be regenerated.

## Troubleshooting

**The page shows PHP source code, or the browser downloads `index.php`.**
PHP isn't connected to the web server. Check the PHP part of your distribution's section above, then restart the web server, and PHP-FPM if you use it.

**Thumbnails take long, or the page is slow every time.**
They aren't being saved. Check that the web server user owns `.thumbs`. On Fedora, also check the SELinux step. *Administration → Thumbnails* shows whether the count goes up.

**Thumbnails look like the full images and pages are slow.**
The `gd` extension is missing. Check with `php -m`.

**Phone photos appear sideways.**
The `exif` extension is missing.

**"Could not save" when starring, or a warning on the admin page.**
The web server can't write to `.gallery-data`. Fix its owner (see your distribution's section above), and on Fedora the SELinux context.

**Some pictures never get a thumbnail.**
The *Create missing* result lists them. Usually the file is damaged or isn't really an image. Very large images may also need more memory: the gallery asks for 512 MB, but some hosts limit `memory_limit` in `php.ini`.

**A gallery I just copied isn't at the top of *Recent*.**
Some copy methods keep the folder's original date: `rsync -a`, `cp -a` or `cp -p`, and extracting an archive. To mark the gallery as new, run `touch` on its folder, for example `touch "Viajes/2025/Cartagena"`.

**A folder doesn't appear.**
Folders whose names start with a dot are hidden. Also check that the web server can read the folder: `sudo -u www-data ls /path/to/folder`, using the user for your distribution.

**Where are the error messages?**
In the web server's error log:

- Ubuntu: `/var/log/apache2/error.log` or `/var/log/nginx/error.log`
- Fedora: `/var/log/httpd/error_log`, `/var/log/nginx/error.log` or `/var/log/php-fpm/www-error.log`
- Arch: `journalctl -u httpd`, `journalctl -u nginx` or `journalctl -u php-fpm`
