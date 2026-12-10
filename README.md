# Rustprism

Image compression for Magento 2 and Mage-OS, written in Rust. Converts images to WebP and AVIF with cron, and serves them with picture tags and the original as fallback. Includes background images, lazy loading and main image first. Originals are never changed.

## The problem

A shop serves its pictures as JPEG and PNG. The same pictures as WebP or AVIF are smaller, and
current browsers show them: over whole catalogs the copies measured between a fifth and a little
over half of the originals' bytes (see RESEARCH.md). Magento does not make such copies, and its
product list templates mark every product picture to load late, also the first one a visitor sees.

## What the module does

1. **Makes smaller copies.** A background job writes a WebP or AVIF copy of every JPEG and PNG
   under `pub/media` into a folder of its own (`pub/media/optimized`). A small Rust program does the
   pixel work. Every copy that is smaller than its original is kept. Originals are never changed.
   On the first pass every picture gets a WebP copy first, because that is quick, and then its AVIF
   copy; a picture added later gets its AVIF copy directly. The WebP only stands in: a day after a
   picture has its AVIF copy, the WebP is removed.
2. **Offers the copies in storefront pages.** A picture that has a copy is wrapped in a `<picture>`
   element. The original stays the fallback, so a browser that cannot show the copy shows the
   picture as before. The product gallery of Magento gets the copies of its pictures as well.
3. **Loads pictures in a sensible order** (optional). Pictures are counted from the start of the main
   content: the first two load at once, and the first large one of them gets priority; every later
   picture loads when the visitor comes near it. The rule goes by count, not by where a picture
   shows on the screen.

4. **Makes Magento's own resize faster.** `catalog:images:resize` draws every size in PHP, one core
   per process, and decodes the original again for every size. With this on, Magento still decides
   every size and path, and the Rust program decodes each original once and draws its sizes on all
   cores. Whatever it does not handle, Magento draws as before. The first view of a new product
   picture uses the program too, on a few threads; for small originals on a real shop it was not
   faster than PHP.

With everything switched off, the HTML of pages is exactly as without the module. Two parts stay in
place and pass everything through: a small mixin on the product gallery's script, which changes only
data the module marked, and the image factory the module hands Magento's resize service, which
leaves every picture to Magento. The module adds no database table and no class preference. If
anything is wrong with the program, no copies are made and Magento draws every resized picture
itself.

## What it brings

Measured on a production shop with about 450,000 pictures:

| | Before | After (WebP) |
|---|---|---|
| Originals against their WebP copies | 15.2 GB | 3.8 GB |
| Picture bytes of the home page | 1,314 KB | 720 KB |
| Picture bytes of a category page | 306 KB | 274 KB |
| Picture bytes of a product page | 527 KB | 456 KB |

These were measured with WebP copies; the AVIF pass over that shop was not measured. The page rows
are a lab measurement in a browser with a phone-sized window and an empty cache, not the traffic of
real visitors.

The resize, on a production shop with 8 cores: the resize command for the same 1,184 resized product
pictures took 75.2 seconds with PHP and 21.4 seconds with the program. Both include the 9.0 seconds
the command takes when every file exists already.

Smaller pictures save transfer. They do not by themselves make a page fast that is held back by
scripts and style sheets: the Lighthouse score of that shop did not change.

## Requirements

- Magento 2.4.8 to 2.4.9, or Mage-OS 3.5 to 4.x
- PHP 8.2 to 8.5, allowed to start programs (`proc_open`)
- Linux on x86_64 or aarch64, glibc 2.34 or newer
- Media as plain files on the local disk

## Install

```
composer require storeframe/module-rustprism
bin/magento setup:upgrade
bin/magento rustprism:status
```

Everything but one setting is on from the start. The background job begins to make the copies with its next run
(every five minutes). A page rendered after a copy exists offers it; until then it shows the
original as before. Pages the page cache (or a cache in front of it) already holds keep the original
until they are rendered again: the module never cleans the page cache. `rustprism:status` says
whether the program and the storage pass their checks, and how many pictures are waiting.

Look at the storefront when few pictures are waiting: a category, a product, a content page, and a
product whose picture changes with an option.

To start one step at a time instead, switch off before the first run and switch on per step:

```
bin/magento config:set rustprism/output/enabled 0
bin/magento config:set --scope=stores --scope-code=<code> rustprism/output/enabled 1
bin/magento cache:clean config full_page
```

Updating from 0.3.0 or older: the copies move from `pub/media/rustprism` to `pub/media/optimized`
by themselves with the next run. Clean the page cache afterwards.

To switch off every change to pages, set all of these to 0 and clean the same caches. Lazy loading,
the main picture first and width and height change pages without any copies, so
`rustprism/output/enabled` alone does not switch them off:

```
bin/magento config:set rustprism/output/enabled 0
bin/magento config:set rustprism/output/lazy 0
bin/magento config:set rustprism/output/priority 0
bin/magento config:set rustprism/output/dimensions 0
bin/magento cache:clean config full_page
```

`rustprism/output/dimensions` is off by default; the line matters only where it was switched on. Where
a value was set for a website or store, set 0 at that scope too. The copies can stay, or the
folder `pub/media/optimized` can be deleted as a whole (clean the page cache afterwards).

## Settings

Stores > Configuration > Advanced > System > Rustprism. All are on by default except width and height; a shop
that updates keeps what it had set and gets the new defaults for the rest.

| Setting | Path | Scope |
|---|---|---|
| Make smaller copies of pictures | `rustprism/compression/enabled` | shop |
| Offer the copies in storefront pages | `rustprism/output/enabled` | website, store |
| Offer the copies for background pictures named in the page's style blocks | `rustprism/output/backgrounds` | website, store |
| Offer the copies in the product gallery | `rustprism/output/gallery` | website, store |
| Load pictures further down the page later | `rustprism/output/lazy` | website, store |
| Load the main picture first | `rustprism/output/priority` | website, store |
| Give pictures their width and height (off by default) | `rustprism/output/dimensions` | website, store |
| Draw resized product pictures with the program | `rustprism/resize/enabled` | shop |

The copies end up as AVIF. At the fixed qualities the module uses (AVIF 65, WebP 80) an AVIF is
about 0.29 of the bytes of a quality-85 JPEG and a WebP about 0.43; at equal measured quality the
two are about the same size (`rust/README.md`). An AVIF copy takes about ten times the processor
time of a WebP, so the first pass over a large catalog takes hours in the background (measured:
46,000 pictures, 2.4 GB, in 8 hours 11 minutes on a four-core server where the job uses two cores).
That is why the job makes a WebP copy of every picture first: on that same server every picture had
its WebP copy after 45 minutes. Then it adds the AVIF copies, and a page rendered after a copy
exists names it. The WebP only stands in. Once a picture has its AVIF copy, pages name that alone; a
day later the WebP file is removed, so no page the cache kept still asks for it (a page cache set to
keep pages longer than a day sets that wait instead). A browser that cannot show AVIF, a few percent
of visitors on old versions, then gets the original picture. A picture whose AVIF copy would be
larger than the original keeps its WebP. A picture added later gets its AVIF copy directly, with the
next run of the job. There is no admin field for the formats; a server that must not spend the
processor time on AVIF can set `rustprism/compression/formats` to `webp` with `bin/magento
config:set`. Clean the page cache after changing a setting of the six that begin with
`rustprism/output`.

## Commands

| Command | What it does |
|---|---|
| `bin/magento rustprism:status` | says whether the module can work, how many pictures have a copy, and what the last run did |
| `bin/magento rustprism:convert` | does by hand what the background job does; options `--path=`, `--budget=<seconds>`, `--format=` |

## Leaving a picture alone

Put `data-rustprism-skip` on an `<img>`, or on any element around it:

```html
<img src="…" data-rustprism-skip>
```

## Limits

- A wrapped picture has one more element around it. A style or script that addresses the picture
  as a direct child (`a > img`) no longer matches it. Use the attribute above, or change the
  selector.
- Not covered: pictures that other scripts put into the page (a gallery that is not Magento's own,
  cart and wishlist), pictures named in style sheets, GIF and SVG, media on remote storage.
- Width and height is off by default: where a style caps a picture's height without freeing its
  width (`max-height` on a logo), the picture would be shown squeezed. Check such pictures before
  switching it on.
- The module does not make narrower pictures for phones. That was investigated and not built.
- The program draws resized pictures the way Magento's standard GD2 adapter does, also on a shop
  set to another adapter, where only what the program leaves is drawn by that adapter. Switch
  `rustprism/resize/enabled` off to keep that adapter's pictures.

## More

- [RESEARCH.md](https://github.com/Storeframe/module-rustprism/blob/main/RESEARCH.md): how the
  module works in detail, what it costs, what was investigated and measured (also the faster catalog
  resize and narrower pictures for phones), what did not work, and what was not tested.
- `rust/README.md` in the repository: the program, its tests and the release build.

Tests: `cd dev/tests/unit && ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Storeframe/Rustprism/Test/Unit`
from a Magento project that has the module in `app/code/Storeframe/Rustprism`. They need no
database and no program.

Architected by **Laurentius Judhianto** at [StoreFrame](https://www.storeframe.io).
