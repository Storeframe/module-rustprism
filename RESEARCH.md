# Rustprism: how it works, and what was investigated

The README says what the module is for and how to switch it on. This file holds the rest: how it
works in detail, what it costs, what was considered, measured, built, dropped and not tested.
Numbers come from two places: a throwaway Mage-OS 3.6 shop in production mode with a sample
catalog, and one real shop with a custom theme, a front cache and about 450,000 pictures (15.5 GB).

| Part | What is in it |
|---|---|
| The problem | what was to be solved |
| Ideas, and what became of each | every idea in one table |
| How it works | copies, the background job, pages, commands, the program, limits |
| What it costs | processor time, memory, bytes |
| Findings that shaped the design | small tests that decided a rule |
| What was tested, and the result | the proofs |
| Faster catalog resize | one setting, on by default: how it works and what was measured |
| Narrower pictures for phones | investigated, not built |
| What did not work, or not at first | defects and their state |
| Not tested | what nobody should assume |

## The problem

1. Shop pictures are served as JPEG and PNG only. WebP and AVIF copies of the same pictures are
   much smaller. Magento itself does not make such copies.
2. Magento's product list templates mark every product picture `loading="lazy"`, also the first
   one, and content pictures not at all.
3. A full `catalog:images:resize` is slow: PHP works on one core per process (queue consumers with
   `--async` can share the work) and decodes the original again for every size. The first visitor
   of a new picture waits while PHP makes all its sizes.

The module solves 1 and 2. Point 3 is solved by a part of its own with one setting (see "Faster catalog
resize").

## Ideas, and what became of each

| Idea | Result | Kept? |
|---|---|---|
| Smaller copies made in a background job, in a folder of their own | WebP 31 % and AVIF 21 % of the original bytes on a sample catalog; 24 % (WebP) on the real shop | **Yes**, the core of the module |
| Offer the copies with `<picture>` and keep the original as the fallback | One cached page serves every browser; nothing to configure in the web server | **Yes** |
| Lazy loading and priority for the main picture, by position in the page | Works; no measurable change of the Lighthouse score on the real shop | **Yes** since 0.3.0, two settings |
| Copies for background pictures named in a `<style>` element of the page | Works: a second declaration with `image-set()` and `type()`; a browser without it keeps the original | **Yes** since 0.4.2, one setting |
| Choose the format in the web server from the `Accept` header | Needs web server and cache changes on every installation, and a cache that varies by header | No |
| An image service in front of the web server | Same objection, plus a new service to run | No, designed only |
| Write the copy next to its original (`a.jpg.avif`) | Mixes the module's files into folders Magento and other modules own and empty | No: one folder of its own |
| Name the copy folder after the module (`media/rustprism`) | Works, but puts a module's name into every picture address | No since 0.4.0: `media/optimized`, with an owner file against collisions |
| A database table that records every copy | Built first, then removed: the files already say everything | No: the files are the truth |
| Make a missing copy while the visitor waits | A slow request, and work in the request path that can fail | No: the background job only |
| AVIF for every resized size at resize time | 43.7 s for 960 files on eight cores | No: too slow for the request path |
| Rewrite pictures that scripts control (option pickers, lazy loaders) | A script that swaps `src` would fight the `<source>` elements | No: left alone; a small script removes the sources when `src` changes |
| Give the product gallery the copies through its own data | All gallery pictures of a real product page load as copies in three browser engines, none twice | **Yes** since 0.4.11, one setting |
| Faster catalog resize in Rust (PHP decides, Rust draws) | A full resize in 25 s against 131 s in a throwaway shop; 21.4 s against 75.2 s for the same pictures on a real shop (12 s against 66 s less the command's own time) | **Yes** since 0.4.8, one setting, on by default since 0.4.9 |
| Narrower widths for phones (`srcset` ladder 320 to 1024 px) | Estimated gain of 3 % of picture bytes on 3x phones | No, see its section |

## How it works

Requires the framework package `magento/framework` 103.0.8 or a later 103 release. The module has one
plugin on the page result of the storefront, one cron job in a group of its own, two commands and
its settings; no database table, no observer, no preference. The resize part adds one plugin
and one constructor argument on Magento's resize service (see "Faster catalog resize").

| Part | What it does |
|---|---|
| `Model/Copy/Locator.php` | from a picture's URL to its media path, and the path, URL and state of its copy |
| `Model/Copy/Walker.php` | walks the media directory for pictures, and the copy folder for what is left of removed originals |
| `Model/Copy/Converter.php` | hands a few pictures to the program and leaves a copy or a marker for each |
| `Model/Copy/Run.php` | one run: lock, time budget, the place the next run goes on from |
| `Cron/Convert.php` | the background job: every five minutes, with a budget of four minutes |
| `Plugin/RewritePictures.php`, `Model/Html/` | offers the copies in storefront pages |
| `view/frontend/` | one CSS rule and one small script, loaded only while page output is on |
| `Model/Binary.php`, `Model/Readiness.php` | finds the binary, checks it, runs it without a shell; any problem means the module does nothing |
| `Model/Image/`, `Model/Batch.php`, `Plugin/FlushBatch.php` | the resize part: records the sizes Magento asks for and has the program draw them |
| `rust/` | the program's source, tests and build scripts (`rust/README.md`); not part of the installed package |

**Where copies live.** The copy of `pub/media/<path>` in a format is `pub/media/optimized/<path>.<format>`,
for example `pub/media/optimized/catalog/product/a/b/ab.jpg.webp`. Nothing is written next to an
original, no original is ever changed, and the web server needs no change: the copies are plain media
files.

**Whose folder it is.** The folder has a plain name, so that picture addresses say what the files
are and not which module made them. Something else could have made a folder of that name. The first
run therefore puts an empty file `.rustprism` into the folder, and a folder that holds files but not
that one is never written to or cleared: `rustprism:status` says so and no copies are made. Up to
0.3.0 the folder was `pub/media/rustprism`; the first run after an update renames it, so no copy is
made twice. Pages in the page cache name the old addresses until they are rendered again (the
originals are shown meanwhile): clean the page cache after such an update.

**The files are all there is to know.** There is no list of copies anywhere else.

| At the copy's path | Meaning |
|---|---|
| a file with content, not older than the original | a good copy; pages offer it |
| an empty file, not older than the original | a marker: this original was tried and gets no copy (the copy would be larger than the original, a kind the program does not convert, or a failed conversion) |
| a file older than the original, or nothing | work for the next run |

A copy gets the modification time of the original it was made from. An original that is replaced has
a newer time than its copy, so pages rendered from then on stop offering the old copy at once, and
the next run makes a new one. A page the page cache already holds goes on naming the copy and shows
the old picture until that run has written the new copy to the same path, five minutes later at
most while the job keeps up. A marker is tried again only when the original becomes newer. The
comparison is by modification time: an original replaced by a file with an older time (a restore
that keeps old times, for example) keeps its copy until the copy is removed by hand.

**Which pictures.** Every JPEG and PNG file under the media directory, by its name, including the
resized pictures under `catalog/product/cache`. Never the copy folder itself, a folder named `tmp`
at any depth, or the first-level folders `captcha`, `import`, `importexport`, `downloadable`,
`customer`, `customer_address` and `custom_options` (Magento's temporary and import folders and the
ones a web server does not hand out). A folder below the media directory that holds a `.htaccess`
file is taken as private and is not entered either, whichever module made it. A folder that is a link
is not entered. A picture of more than 25 million pixels gets a marker, so that one huge upload
cannot use up the memory of the server. A copy that could not be written (a full disk) leaves no
marker and is tried again by the next run. The program converts
only what it reproduces faithfully. Every kind of PNG is read (palette PNGs as PNG optimisers write
them, with their transparency; 16-bit and low-depth ones), but animated PNGs, pictures with an Exif
rotation, pictures with a colour profile other than sRGB and the other kinds listed in
`rust/README.md` get a marker and stay as they are.

### The background job

`storeframe_rustprism_convert` runs every five minutes in a cron group of its own
(`storeframe_rustprism`, in a separate process, so it does not hold up other cron jobs; its timings
are under Stores > Configuration > Advanced > System > Cron like every group's). One run:

- holds a lock, so a second run (or `rustprism:convert`) started meanwhile ends at once;
- walks the media directory in the order of the names and looks at each entry once (one `stat`), and
  once at each copy;
- converts what has neither a good copy nor a marker, in lists of four pictures per thread, and checks
  its four-minute budget before every list. The program may take what is left of the budget and half
  a minute for a list, so a run ends half a minute after its budget as a rule. At the very latest it
  ends three and a half minutes after it: when the program ends badly on a list right at the end, one
  picture of that list is still handed over alone, with the three minutes one copy may take. A list
  of one picture that is stopped because the budget ended is handed over once more in the same way,
  so only a picture that had those three minutes gets a marker for taking too long;
- uses half the processor cores (at least one), and starts the program through `nice` at the lowest
  priority where the system has `/usr/bin/nice` or `/bin/nice`;
- when the budget ends, writes the picture it stopped behind to `var/rustprism/cursor.json`; the next
  run goes on from there;
- when the walk is through, walks the copy folder and removes copies and markers whose original is
  gone, and the folders that are empty afterwards. A removed original is a broken picture on any page
  that still names it, so its copy does not wait for anything.

When the program ends badly on a list, its pictures are handed over one at a time, and the picture it
cannot get through alone gets a marker. No copy is ever made while a visitor waits for a page.

### What pages get

While page output is on for a store, a full storefront HTML page is rewritten after it is rendered and
before the page cache keeps it. An `<img>` whose picture has a good copy becomes

```html
<picture data-rustprism><source type="image/webp" srcset="…/media/optimized/wysiwyg/a.jpg.webp"><img src="…/media/wysiwyg/a.jpg" alt="…"></picture>
```

with one `<source>` per format that has a copy, AVIF before WebP, and the `<img>` byte for byte as it
was. A browser that cannot show a format loads the original. An `<img>` that has a `srcset` gets a
source only when every picture of that `srcset` has a copy in the format; the source lists the copies
with the same descriptors and the same `sizes`. Nothing else is added or changed, no other byte of
the page changes, and a page that was rewritten is not changed by a second pass.

Whether a copy is good is read from the files while the page is rendered: one `stat` per copy and one
per original that has a copy, each remembered for the request. Whatever goes wrong while rewriting,
the page goes out as it was rendered and the reason is logged once.

Left exactly as they are:

- everything that is not a whole storefront HTML page: fragments, JSON, admin pages, emails;
- an `<img>` inside any `<picture>`, or inside a script, template, noscript, textarea or comment;
- an `<img>` inside an element that carries `data-gallery-role`: the core gallery widget builds the
  gallery from its own data. The one exception is the picture the gallery shows before its script
  starts, while the gallery is offered copies (see "The product gallery");
- an `<img>` with `data-src`, `data-srcset`, `data-lazy`, `data-bind`, `:src` or `x-bind:src` (a script
  sets its picture);
- an `<img>` with **`data-rustprism-skip`**, or inside any element that carries it: the opt-out for a
  picture or for a part of a template, `<img src="…" data-rustprism-skip>` or
  `<a href="…" data-rustprism-skip><img src="…"></a>`;
- an `<img>` whose `src` is not a plain URL of a media picture of the store: a query string, another
  host, a data URI, a folder that gets no copies. Since 0.4.5 one query string is accepted: `?___store=<code>` and
  nothing else, which Magento puts behind every product picture when "Add Store Code to Urls" is on.
  It names the same file; the copy is offered without it. Any other query can stand for another
  picture (a size, a version), so it is left alone;
- a picture that an image preload of the page names (`<link rel="preload" as="image">`) when that
  preload stays as it is, which would otherwise be downloaded twice. Since 0.4.1 a preload follows its
  picture: when every picture it names has a copy, and every `<img>` that shows one of them is wrapped
  with the same format first, the preload names the copies and gets their `type`. A preload that
  already has a `type`, or that names anything without a copy, stays, and so do its pictures. Found
  on a real shop where another module preloads the first pictures of every page: before this, exactly
  the pictures that matter most for the first view kept their JPEG;
- a tag that is written in a way that leaves a doubt about its attributes;
- every picture without a good copy.

With page output on, pages also load one CSS rule, `picture[data-rustprism]{display:contents}`, so that
the image inside is laid out as it was without the wrapper, and one small script without dependencies
(`view/frontend/web/js/picture-sources.js`). When other code changes the `src` or `srcset` of a wrapped
image (an option picker that swaps the product picture, for example), the script removes the sources
so that the image shows what that code set; it does the same when a copy cannot be loaded, so the
original is shown.

**Known limit: selectors that count on the image's parent.** A wrapped image has one more element
around it. The CSS rule keeps its box where it was, but a selector that addresses the image through
its place in the tree no longer matches it: `a > img` (direct child), `a > img:first-child`,
`img + span` and the like, in a style sheet or in a script. A theme that styles images that way
loses that style on wrapped images (a border, a width). There is no way to offer another format with
the original as the fallback without the wrapper, so this is not worked around: use the opt-out
attribute on the image or on its container, or change the selector to `a img` or
`a > picture > img`. This is the reason page output is a switch of its own, per store.

### Fixed values

WebP quality 80, AVIF quality 65, every copy kept that is not larger than its original (up to
0.4.11 a copy had to be at least 10 % smaller; since 0.4.13 the first whole run after an update
removes the markers left under that rule once, so those pictures are tried again), half the
processor cores, four minutes per run. The qualities were measured (`rust/README.md`): a WebP at
80 is about 0.43 of the bytes of a quality-85 JPEG, an AVIF at 65 about 0.29, and an AVIF takes about
ten times the processor time of a WebP.

Pages offer the formats that are set, when their copies exist. A format that is switched off stays
on disk and is not offered.

**The default is both formats (since 0.4.10; WebP alone before).** Up to 0.4.16 a page named the
AVIF copy first and the WebP copy second, so a browser without AVIF still got a smaller picture;
since 0.4.17 a picture with a good AVIF copy is named as AVIF alone, and a browser without AVIF gets
the original (see "The WebP only stands in"). A shop that ran with WebP keeps its copies; the
background job adds the AVIF copies picture by picture, and a page rendered after a copy exists
offers it (pages the page cache kept go on naming what they named until they are rendered again).
The price is processor time, about eleven times that of WebP on the sample catalog (257 s against
23 s; about ten times in the quality measurement of `rust/README.md`), and the disk space of a
second copy. A whole first pass with both
formats was measured on a test shop (0.4.11, four cores, two threads for the job, cron every five
minutes with its four-minute budget): 46,074 pictures, 2,358.5 MB, from the first copy to the last
in 8 hours 11 minutes, none failed. 46,012 AVIF copies take 857.1 MB (64 % smaller than their
originals); 45,522 WebP copies take 1,266.3 MB where their originals take 2,261.7 MB (44 %
smaller). The speed followed the bytes, not the count: about 50 pictures a minute over the large
pictures, and the last 23,000 small ones within an hour. The pictures left without a copy after
the retry of 0.4.13 (62 for AVIF, 552 for WebP) are those whose copy would be larger. The first
AVIF pass over the real shop (450,000 pictures) was not measured; WebP alone took 55 minutes
there. There is no admin field for the formats since 0.4.15: with WebP made
first, a shop is lighter early and gets its AVIF copies with time. The value
`rustprism/compression/formats` is still read (`webp`, `avif` or `avif,webp`), for a server that
must not spend the processor time on AVIF; it can be set with `bin/magento config:set`.

**WebP first, then AVIF (0.4.14).** With both formats set, the first walks over the media
directory make the WebP copy alone. When such a walk has come through, an empty file
`.first-pass` in the copy folder says so, and every later walk makes whatever is missing in both
formats. A new shop therefore has a smaller copy of every picture after about a tenth of the
whole time, instead of picture by picture over all of it; the whole time is the same. Measured
on the test shop of the 8-hour pass above (46,074 pictures, two threads): from the first WebP
copy to the last in 44 minutes 43 seconds, none failed, and the first AVIF copy 8 seconds later. Deleting the copy folder deletes the file too, so the order starts over.

**The WebP only stands in (0.4.17).** With both formats set, a picture that has a good AVIF copy
needs no WebP: none is made for it, and pages name the AVIF copy alone from the moment it may be
offered (`Locator::offered`). The WebP file that is there stays one wait longer and is then
deleted by the background job (`replaced` in the result of a run). The wait is the lifetime of
the page cache (`system/full_page_cache/ttl`) and a day at least, counted from the change time of
the AVIF file: by then no page the cache kept names the WebP. No timer and no table: the job
compares that time when its walk passes the picture. The price of the single step: a `srcset`
is rewritten only when every picture in it has a copy of the same format, so while only some of
its pictures have their AVIF copy the tag is left as it is, with the originals; that lasts until
the AVIF pass has reached the others. 0.4.16 named both formats for a wait first to avoid that,
and was simplified. A picture without a good AVIF copy (a marker: the copy
would be larger, or the picture is not converted) keeps its WebP. A browser without AVIF then
gets the original; that was chosen for the disk space, about half of the originals' bytes as WebP
on the measured shop. In the status, a picture with its AVIF copy does not count as waiting for a
WebP. A picture added after the first walk gets the AVIF copy alone (0.4.18); before that it got a
WebP in the same run that nothing named and that was removed a day later. Its WebP is made in the
walk after, and only when the AVIF copy turned out not smaller. With the formats value set to `webp` alone nothing is retired. Not proven on a shop yet: the
removal itself, which starts a day after the AVIF copies (unit tests only).

### The product gallery (0.4.11, setting `rustprism/output/gallery`)

The core gallery builds its pictures from data in the page: a list of items with the URLs `thumb`,
`img` and `full`, in a `text/x-magento-init` script. One cached page goes to every browser, so the
data cannot simply name a copy: a browser that cannot show the format would show nothing. And a
wrapped placeholder alone made the browser load a copy and then the original (see the findings).

So the page says which copies exist, and the browser's own choice decides:

- A URL of a gallery item whose picture has a copy gets a mark behind it: `…/a.jpg#rp=aw,31`. `a`
  and `w` are the formats that have a copy, and the number is the length of the URL up to the media
  directory, behind which the copy folder goes. A mark is the fragment of the URL: a browser does
  not send it, so anything that loads a marked URL without knowing the mark loads the original.
  Only values of the keys `thumb`, `img` and `full` are looked at, and only plain URLs of media
  pictures (`Model/Html/GalleryData.php`).
- In front of the first marked script the page carries a hidden `<picture>` with an AVIF and a WebP
  source that name no file. The browser takes the first source whose type it can show, without
  loading anything, and so says which format it takes.
- A mixin on `mage/gallery/gallery` (`view/frontend/web/js/gallery-copies.js`) takes the marks off
  before the gallery sees its data and names the copy in the format the browser took. The same is
  done with the pictures the gallery is handed later, when an option changes them.
- The picture the gallery shows before its script starts is wrapped like any other picture and can
  be the one that is loaded first. The gallery then asks for the same copy, which the browser has
  already.

Measured on a real shop (custom theme on the core gallery, scripts bundled, product with six
pictures; Chromium, Firefox and WebKit): with WebP copies all 10 product picture requests were WebP,
none was an original, none was asked for twice, no picture was broken and no script error was
logged. With AVIF copies of some of the pictures, each engine took AVIF where it existed and WebP for
the rest (6 and 4 requests). Before, the same page loaded every gallery picture as JPEG.

Not tested: a product whose options change the gallery pictures (the marks and the later hand-over
are covered by unit tests only), the full-screen view, and a storefront with another gallery script,
which reads the marked URLs as plain URLs and loads the originals.

### How pictures load

**Background pictures (0.4.2, setting `rustprism/output/backgrounds`).** A page can name a picture
as a background in a `<style>` element (content written in the admin often does, for a banner at the
top of a page). Such a picture is no `<img>`, so it kept loading as the original although its copy
existed. With the setting on, a declaration `background-image: url(…)` or `background: … url(…) …`
that names one media picture with a good copy stays as it is and gets a second declaration right
behind it:

```css
.hero { background-image: url('/media/wysiwyg/hero.jpg');background-image:image-set(url("/media/optimized/wysiwyg/hero.jpg.webp") type("image/webp"),url("/media/wysiwyg/hero.jpg")) }
```

A browser that knows `image-set()` with `type()` takes the first copy it can show; any other browser
drops the second declaration as invalid and loads the original as before. Either way one file is
loaded. `!important` is carried over. Left alone: a declaration with more than one picture or with a
function next to it (a gradient, a colour function, a second layer), a URL with a query string (other
than the store code) or of another host, a picture named by an image preload that stays as it is, a `<style>` with a type
other than CSS or inside a script, template or comment. Not read at all: `style` attributes, style
sheets in files, and backgrounds that a script sets from data attributes.

**Width and height (0.4.3, setting `rustprism/output/dimensions`).** An `<img>` anywhere in the page
that states neither a width nor a height gets both from the header of its file, when it is a media
picture on the local disk. The browser then keeps the place free before the picture has loaded and
the page does not jump (layout shift). A theme must scale pictures with `height: auto`, as the core
themes do; one that does not would show such a picture stretched, and switches the setting off. A
picture that states one of the two, that a script sets, that opts out or that is no local media
picture is left as it is.

**Width and height is off by default (0.4.4).** On a production shop it distorted pictures whose
style caps the height without freeing the width (`max-height: 30px` on payment logos, a fixed
`height` on an icon): with a stated width the browser keeps that width and squeezes only the height.
Without the attributes the browser scales both. The module cannot see such rules, they sit in style
sheets. On the shop where the setting was measured the layout shift did not change (home 0.13 to
0.22, category 0.14 to 0.16, on and off). No measured gain and a real risk: the setting stays, for a
shop that has checked its pictures, and is off unless switched on.

**Defaults (0.4.3, changed in 0.4.4).** Every setting except width and height is on by default. Each one does nothing where its condition
fails (no usable program, media not on the local disk, no copy yet), so a shop that only installs
the module gets copies and pages that offer them without a further step.

The last two settings change the `<img>` tags themselves. They need no copies and work with media on
any storage. Pictures are counted in page order from the first `<main>` start tag, or from the start
of a page that has none; pictures before it (a logo in the header) are not touched.

- **Load pictures further down the page later.** The first two pictures lose a `loading="lazy"`
  (Magento's product list templates put it on every product picture, also the first). Every later picture
  that has no `loading` and no `fetchpriority` attribute gets `loading="lazy"`.
- **Load the main picture first.** On a page where no picture has `fetchpriority` and none is preloaded,
  the first of those two pictures that is at least 200 pixels wide gets `fetchpriority="high"`, and
  loses a `loading="lazy"`. The width is the `width` attribute when it is a plain number, otherwise
  the width of the file when it is a media picture on the local disk; a picture of unknown width is
  not taken.

Pictures that a script sets (the attributes and containers listed under "What pages get"), that carry
`data-rustprism-skip` or that are written in a doubtful way are counted and left as they are. Pages
in the page cache change when they are rendered again: clean the page cache after switching.

Limits: position is all the module knows. Two pictures of which the theme shows one on phones and
one on desktops both load at once when they come first. A picture that a script measures before it
is shown (some sliders) can need `data-rustprism-skip` on it or on its container.

### Commands

```
bin/magento rustprism:status
```

```
binary:        /var/www/html/vendor/storeframe/module-rustprism/bin/rustprism-x86_64
version:       rustprism 0.5.1 (accepted: rustprism 0.5.1)
binary check:  ok
storage:       ok
compression:   on (rustprism/compression/enabled), formats: avif, webp
conversion:    READY: a background job makes copies every five minutes
page output:   on (rustprism/output/enabled, as set for the default store)
pictures:      9772 (812.4 MB)
webp:          9340 copies (790.1 MB of originals as 371.9 MB), 312 markers, 120 waiting
last run:      2030-01-02T03:05:00+00:00: 9772 pictures seen, 96 converted (9.1 MB of originals as 4.0 MB), 3 skipped, 0 failed (3 not_smaller), 0 copies of removed originals removed, 31.20 s in the program; the walk is through
```

`conversion` is `READY`, `OFF` or `NOT READY: <why>` (no format chosen, media not on the local disk, a
binary problem). The numbers are counted from the files in one walk of the media directory. `last
run` is the last run of the background job or of `rustprism:convert`, kept in
`var/rustprism/last_run.json`. The exit code is 1 when making copies is on and a check fails, 0
otherwise.

```
bin/magento rustprism:convert [--path=<folder or file>] [--budget=<seconds>] [--format=avif|webp]
```

Does what the background job does, under the same lock. Without options it walks the whole media
directory until it is through.

| Option | Meaning |
|---|---|
| `--path=wysiwyg/banners` | only this folder or file under the media directory (the copy folder is then not cleared, and the place of the background job stays as it is) |
| `--budget=600` | end after that many seconds; the next run goes on |
| `--format=avif` | only this format, also when it is not among the configured ones (to prepare copies before switching a format on) |
| `-v` | a line after every list |

It does nothing while making copies is switched off or a condition fails, and says why; the exit code
is then 1. Neither command ends with an uncaught error.

### The binary and its pin

`bin/rustprism-<arch>` is shipped with `bin/rustprism-<arch>.sha256` next to it. The module runs the
binary only when its sha256 equals that pin and `--version` answers the one version this module
release accepts. The pin is there to notice a damaged file or a build that does not belong to this
release. It is not a protection against tampering: whoever can write the module's folder can write
the pin as well.

The hash and the version are checked once per process that uses the program (a run of the cron job
or of a command), before anything is run. Requests for pages never check or start the program.

A missing binary, a wrong checksum, another version, or a PHP that may not start programs
(`proc_open` in `disable_functions`) all mean the same: no copies are made, `rustprism:status` says
why, the cron job logs one warning per run, and pages go on offering the copies that exist.

### Switching off, and deleting the copies

Pages rendered before a copy was written show the original until they are rendered again; the module
never cleans the page cache. To switch off every change to pages, set `rustprism/output/enabled`,
`rustprism/output/lazy`, `rustprism/output/priority` and, where it was switched on,
`rustprism/output/dimensions` to 0, and clean the config and page caches: pages are as before. The
last three change `<img>` tags without copies, so they work while `rustprism/output/enabled` is off.
The copies can stay, or `pub/media/optimized` can be deleted
as a whole: pages rendered afterwards name no copy that is not there, and the background job makes
the copies again while making copies is on. A page the page cache kept from before the deletion names
copies that are gone; the script above shows the originals, at the price of a failed request per
picture and a layout that can shift while the pictures fall back, until that page is rendered again.
Clean the page cache after deleting the folder.

### Not covered

- No narrower widths: the module adds no `srcset` or `sizes` of its own, and `width` and `height`
  only with the setting for them, which is off by default.
- Pictures that other scripts put into the page: a gallery that is not the core one, cart and
  wishlist pictures, content loaded later.
- Pictures named in style sheet files and in `style` attributes (backgrounds in a `<style>` element
  of the page are covered since 0.4.2).
- GIF, SVG and pictures that already are WebP or AVIF.
- Media in the database or on remote storage: no copies are made and pages are not rewritten.
- Access rules that exist only in the web server's configuration: a folder that is protected by a
  rule of the server (an nginx `location`, for example) and not by a `.htaccess` file gets copies
  under `pub/media/optimized/`, and the rule does not cover them there. Give the same path under the
  copy folder the same rule.
- A cache in front of Magento that keeps a page longer than Magento's own page cache does can keep a
  page that names a copy that was removed meanwhile; the original is then shown by the script.
- WebKit (measured with 18.2) fetches the copy of a wrapped `loading="lazy"` image while it reads the
  page, whether or not the image is near the viewport, and asks for it again when the image comes
  into view. Other engines keep loading such images lazily.

### Tests

PHP unit tests are PHPUnit tests (PHPUnit 9.6 to 12) in the Magento layout. They need no binary and
no database: the program is replaced by a stand-in script with the same interface, and the media
directory is a temporary folder. One test, `Test/Unit/Model/Copy/RealConvertTest.php`, joins the
classes to a real build of the program when it finds one (`RUSTPRISM_TEST_BINARY`, or the shipped
`bin/` file) and is skipped with a message otherwise. The page rewriter is tested on a corpus of
markup that only looks like pictures (`Test/Unit/Fixture/html/traps.html`). Run them from a Magento
or Mage-OS project that has the module in `app/code/Storeframe/Rustprism` (or in `vendor/`), with
Magento's unit test configuration:

```
cd dev/tests/unit && ../../../vendor/bin/phpunit -c phpunit.xml.dist ../../../app/code/Storeframe/Rustprism/Test/Unit
```

The Rust tests and the release build are described in `rust/README.md`.

## What it costs

Measured in a Mage-OS 3.6 shop in production mode (nginx, php-fpm 8.4 with opcache, the built-in page
cache; 4 cores, files on a local disk and in the system's file cache).

**The background job with nothing to do.** A run over 100,000 pictures that all have their copies
(a synthetic tree of 250 folders) took 4.4 s with one format and 6.0 s with two, on one core, with a
peak of 109 MB of memory: about three quarters of it the walk with its looks at the copies, the rest
the clearing of the copy folder. That is every five minutes, so about 1.5 to 2 % of one core per
100,000 pictures. When the originals of 200,000 copies were deleted, the run that removed the copies
took 13 s. `rustprism:status` counts by the same walk: 4.0 s and 5.8 s.

**Making the copies.** 1,326 pictures of a sample catalog (32 MB, most of them resized product
pictures) on 2 threads: 23 s in the program for WebP (9.8 MB, 31 % of the originals) and 257 s for
AVIF (6.4 MB, 21 %). 7 pictures got a WebP marker and 24 an AVIF marker (damaged files, copies that were not
10 % smaller, and palette PNGs, which the program did not convert yet when this was measured).

**Rendering a page.** The rewriter takes 3 to 7 ms for pages of 40 to 138 KB with 2 to 17 images,
most of it reading the tags; a look at a file is about a hundredth of a millisecond.
Uncached renders with page output off and on did not differ beyond the spread of the measurement
(category 614 to 641 ms off, 614 to 629 ms on; content page 274 to 304 ms off, 296 ms on; home 451 to
470 ms off, 442 to 457 ms on, medians of ten). A page served from the page cache costs nothing.

**What visitors download** (Chromium, phone viewport, cold cache, all image responses of a page):

| Page | Off | WebP | WebP and AVIF |
|---|---|---|---|
| home | 126 KB | 62 KB | 49 KB |
| category, 24 products | 276 KB | 106 KB | 72 KB |
| product (pictures loaded by the gallery script) | 123 KB | 123 KB | 123 KB |
| content page with large pictures | 928 KB | 679 KB | 635 KB |

The number of requests, the layout shift score and the position and size of every image were the
same in all three states, in Chromium, Firefox and WebKit, with one exception: WebKit asks twice for
the copy of a lazily loaded image (see below), which made 30 requests of 17 on the category page,
still fewer bytes than without the copies (189 KB against 276 KB).

## Findings that shaped the design

| Question | What a test showed | Rule that follows |
|---|---|---|
| What happens when a `<source>` names a copy that is gone? | The browser shows a broken picture; it does not fall back to the `<img>` | A copy is offered only when its file is there at render time, and a script removes the sources when a copy fails to load |
| Parse the page as a document, or scan its tags? | Parsing and writing back changed unrelated bytes of the page; a tag scanner did not, at 1 to 5 ms per page | A tag scanner; every other byte stays |
| When must the page be rewritten? | Magento's page cache saves the page at the default plugin order | The plugin runs before it, so the cache keeps the rewritten page |
| Which picture is the main one? | "The first picture of the page" picked a menu thumbnail | Pictures are counted from the `<main>` element, and the main picture must be at least 200 px wide |
| Which quality? | 25 photos against JPEG at quality 85: WebP at 80 is 0.43 of the bytes, AVIF at 65 is 0.29; AVIF takes about ten times the processor time | WebP 80 and AVIF 65, fixed; WebP alone was the default until 0.4.9, both formats since 0.4.10 |
| Can the product gallery's first picture be wrapped? | The gallery script then loads the original as well: two downloads | Pictures inside the gallery container were left alone; since 0.4.11 the gallery gets the same copy through its data (see "The product gallery") |
| Can option pickers keep working? | They set `img.src`, and the `<source>` would win over it | The script removes the sources when `src` or `srcset` changes |
## What was tested, and the result

**Nothing changes while it is off.** With every setting off, pages were identical to the module
being absent.

**Bytes saved.** Sample catalog: 31.7 MB → 9.8 MB as WebP, 6.4 MB as AVIF. Real shop: 15.2 GB of
originals → 3.8 GB of WebP copies; about 6,100 pictures kept only their original (the copy was not
at least 10 % smaller, or the picture is of a kind that is left alone). The first full pass took
about 55 minutes by cron on that shop.

**What a visitor downloads** (phone viewport, cold cache, WebP):

| Page | Sample shop | Real shop |
|---|---|---|
| Home | 126 → 62 KB | 1,314 → 720 KB |
| Category | 276 → 106 KB | 306 → 274 KB |
| Product | 123 KB, unchanged | 527 → 456 KB |
| Content page | 928 → 679 KB | not measured |

The product page of the sample shop did not change because its gallery is script-driven.

**Lighthouse score.** Unchanged on the real shop (26 with page output off and on, four runs per
state). Pictures were not what held that score down; scripts, stylesheets and fonts were. Smaller
pictures save transfer, they do not by themselves make a slow page fast.

**Browsers.** Chromium, Firefox and WebKit: no broken picture, layout and swatches unchanged, the
original shown when a copy is missing. Replacing a picture, deleting one and deleting the whole
copy folder were each handled.

**When the program is not usable.** Program missing, wrong checksum, `proc_open` disabled: pages
unchanged, no fatal error, the status command says why.

**Cost.** A run with nothing to do over 100,000 pictures takes about 5 s on one core. Rewriting a
page takes 3–7 ms on an uncached render and nothing on a cached one. See "What it costs" above.

**Other code on the same pages.** The real shop runs another extension that lazy-loads pictures
and adds `srcset`; both worked together. The module survived several later deploys of unrelated
code without attention.

**Lazy loading and priority (0.3.0).** On the real shop, with both settings on, the first slider
picture of the home page got `fetchpriority="high"` and loaded in Chromium, Firefox and WebKit; no
picture was missing that was not missing before; cart and checkout worked as a guest. Lighthouse on
the home page, three runs before and after: score 39–47 and 41–51, so no measurable change, as an
earlier test of an eager, prioritised first picture had already shown. With both settings off the
pages were the same as before the release. Lazy loading could not show an effect there: the shop's
other extension already puts `loading` on every later picture, and pictures that say how they load
are left alone. Its rules are proven by unit tests only.

## Faster catalog resize

**The problem.** `bin/magento catalog:images:resize` makes every size of every product picture.
PHP does that on one core and decodes the original again for each size. The same code runs when a
visitor asks for a picture whose sizes do not exist yet. Measured on the real shop (8 cores):

| What | Time |
|---|---|
| 40 originals in 24 sizes each (960 files), PHP | 33.3 s |
| The same, the Rust program on one core | 6.9 s |
| The same, on eight cores | 1.4 s |
| First request of a picture without sizes (24 files made) | 0.3 to 8.8 s |
| The resize command when every file exists | 5 s |

**The design.** Magento keeps deciding everything: which originals, which sizes, every target
path, which files exist already. The module only hands Magento's resize service another image
object (one `di.xml` argument). That object draws nothing; it writes down each job. The jobs go to
the Rust program in batches, which decodes each original once and draws all its sizes on all
cores. A job with a watermark, a format other than JPEG or PNG, or without a width and height is
never written down: Magento draws it as always. Every job the program refuses or fails is drawn by
Magento in the same run. Other modules' steps after a picture is saved still run, once per file.

**What was proven first** (throwaway Mage-OS 3.6 shop, production mode, 58 originals, 22 sizes,
1,232 files; a shared and busy machine, so times are rough):

| Check | Result |
|---|---|
| Full resize | 130.6 s with PHP, 25.4 s with the program (8.6 s of it in the program); 1,071 files drawn by the program, 161 by Magento |
| Same result | same paths, dimensions, file types and permissions as PHP's |
| Second run | no file written, about 1 s |
| First request of a new picture | JPEG of 2,400 px: 5.55 s → 0.62 s; PNG with transparency: 3.92 s → 1.42 s |
| Damaged originals | the same errors and exit code as without the module |
| Resize through the message queue | same files as the command |
| Program missing or with a wrong checksum | Magento draws everything, files identical to PHP's |
| Other modules' steps on save | run exactly once per file, in the same order |
| A watermark on one size | those files drawn by Magento; the run 151 s → 56 s |

**The setting.** `rustprism/resize/enabled`, on by default since 0.4.9 (0.4.8 shipped it off). To
switch it off: `bin/magento config:set rustprism/resize/enabled 0`, then clean the config cache. `bin/magento rustprism:status` says in its `resize:` line whether the program draws, or
why Magento does. The program draws only when all of this holds: the setting is on, media are plain
local files, no module has a plugin on the framework's image object, and the binary passes its
checks. In every other case Magento draws as without the module. Which image adapter the shop is
configured with is not a condition (see below).

**On a real shop** (8 cores, custom theme, GD2 adapter, module 0.4.8 code; 37 product pictures of
12.3 MB together, 32 sizes each, 1,184 files; the cached sizes of these pictures were set aside, the
resize command run, and the shop's own files put back afterwards):

| Check | Magento (PHP) | With the program |
|---|---|---|
| `catalog:images:resize`, whole command | 75.2 s | 21.4 s |
| The same less the 9.0 s the command takes when every file exists | 66 s | 12 s |
| Files made | 1,184 | 1,184, the same paths, dimensions and permissions |
| First request of a picture without sizes (originals of 75 to 220 KB, 32 files made) | 1.2 to 2.1 s | 1.6 to 2.5 s |

The command is the gain. The first request of a small original is not faster: starting Magento and
the program costs as much as PHP needs to draw a small picture. It was faster for large originals in
the throwaway shop (2,400 px: 5.55 s → 0.62 s).

**Shops set to another image adapter.** Until 0.4.10 the program drew only where the configured
adapter was GD2; on a shop set to another one Magento drew everything. Since 0.4.11 there is one
engine for resized pictures whatever the adapter setting: with the setting on the program draws, and
what it refuses or fails is drawn by the configured adapter through the framework's own factory.
Pictures drawn by the program follow GD2's geometry and pixel rules, so on a shop that used another
adapter newly resized pictures can differ slightly from older ones. The `resize:` line of
`rustprism:status` names the configured adapter when it is not GD2. To keep that adapter's
pictures, switch the setting off. Checked on a real shop set to another adapter: the cached sizes
of seven product pictures were set aside and the resize command run; the program drew 224 files
(13.4 s for the whole command, 9 s of which it takes with nothing to draw), each with the same
path, dimensions and file type as the file the shop had before. How the pixels of the two engines
compare was not measured.

**How equal the pictures are.** The 1,184 pairs of that shop, PHP's file against the program's:
104 files are the same byte for byte, and of the rest the mean difference per file is at most 0.10 of
255 levels (0.002 on average). The file sizes together are 54.3 MB and 54.2 MB. Two things differ
by design of the two encoders and are not seen:

- A JPEG's encoder blocks that lie across the edge between picture and frame carry a one-level
  rounding difference of the scaled picture into the frame: a few levels, within 16 px of the edge.
  The same two lossless frames put through one encoder reproduce the difference exactly.
- In two PNGs with transparency, nine fully transparent pixels kept a colour where PHP stores black.
  Nothing is shown at such a pixel.

`Test/golden/run.sh` draws 56 sizes of public pictures with the framework's own adapter and with the
program and compares them against limits fixed beforehand (mean, 99th percentile, 8 x 8 blocks,
frame, file type, file size): 56 compared, 0 outside the limits; 21.1 s against 4.6 s on one thread.

**What it does not speed up.** Sizes with a watermark, sizes without a width and a height, pictures
that are not JPEG or PNG, PNGs with a palette, a transparent colour or sixteen bits, and anything the
program refuses or fails: Magento draws those in the same run.

**Why it has a setting of its own.** It sends no visitor fewer bytes, which is what the rest of the
module is for; it shortens a deploy step and the wait after a mass import. It is also the one part
that reaches into a Magento service, where the rest only adds a plugin on rendered pages. A shop can
switch it off and keep everything else.

**Not proven.** Two first requests for the same picture at once (each starts its own program; the
files are written under temporary names and renamed, so the last one wins with the same picture), a
real picture optimiser of another module on save, the ARM build on a real shop, and a queue consumer
that runs for days (it checks the binary once when it starts), and how the pictures of the program
compare pixel by pixel with those of another image adapter than GD2.

### PNG side data is bounded before decoding (0.4.19, program 0.5.1)

A review on 2026-12-10 found that a small PNG could make the draw job take far more memory than its
budget allows. The `png` crate inflates a picture's colour profile (`iCCP`) when the decoder is made,
up to an allowance it takes from the reader's limits at that moment; the `image` crate's default is
512 MiB, and setting limits on the decoder afterwards does not reach the `png` crate. The draw job
then lifts the decoder's limits for the pixels, which the budget already weighs, but the profile had
been inflated before that. The copy job is not affected: it reads the profile itself, capped at
4 MiB, and refuses a picture whose profile is not sRGB before anything is decoded.

The reader now opens with an allowance of 64 MiB, the `png` crate's own default, for side data and
one row of pixels: far above any real profile or row. A profile that inflates beyond it is skipped
and the picture is still drawn. A chunk stored larger than 64 MiB, or a picture more than about 16
million pixels wide, makes the decode fail, and Magento then draws that picture itself, as for every
picture the program does not handle.

| Check | 0.5.0 | 0.5.1 |
|---|---|---|
| Draw job, 64x64 PNG of 408 KB whose profile inflates to 400 MiB | drawn, 414 MB resident | drawn, 70 MB resident |
| Draw and copy jobs on a real 1200x1200 RGBA PNG and a baseline JPEG | reference | the same bytes |
| Unit test: a 1 MiB profile is read, an 80 MiB profile is skipped | 80 MiB read whole | passes |

## Narrower pictures for phones: investigated, not built

Of 2,000 random pictures of the real shop, 25 %
were wider than 400 px and 18 % wider than 768 px. On the pages, though, a full-width picture on a
3x phone needs about 1,170 px, above a 1,024 px step, so a ladder rarely applies there. Estimated
picture bytes with a ladder against full-size copies (bytes scaled with width to the power 1.7, not
measured): home page −3 % on a 3x phone and −28 % on a 2x phone, product page 0 % and −17 %. It
would need a resize mode in the program, request and index files, and new cleanup rules. Judged not
worth that for a gain in bytes that does not move the score. Seen on the way: the other extension's
resized pictures on the home page were about a third of the width a 3x phone needs, and on the
product page the full-size copies (251 KB) were lighter than what was served with widths (490 KB).

## What did not work, or not at first

| Finding | What happened | State |
|---|---|---|
| Palette PNGs, PNGs with named transparency, 16-bit and low-depth PNGs | The first version refused them, so many logos and icons got no copy | Converted since the first release |
| Flat logos and icons | The WebP is sometimes larger than the PNG | They keep their PNG; by design |
| AVIF speed | 257 s against 23 s for WebP on the same 1,326 pictures | Until 0.4.9 WebP alone was the default. Since 0.4.10 both are made: the AVIF pass is long, runs once in the background, and WebP alone is one `config:set` away (`rustprism/compression/formats`) |
| Memory budget | The first budget counted decoding only. Measured: one 12-megapixel picture peaked at 337 MB for AVIF and 136 MB for WebP against 38 MB assumed, and more cores meant more work done one at a time | Since 0.2.1 each job is weighed by its format (about 32 bytes per pixel for AVIF, 13 for WebP, more with transparency) and admitted against the whole budget: a batch that peaked at 1.37 GiB peaks at 0.54 GiB |
| Freed memory kept per thread by the C library | A batch grew to 1.10 GiB where 0.71 GiB was in use | The program starts itself once more with a trim threshold set |
| Damaged JPEG check | It refused a healthy JPEG with bytes after its end and accepted a truncated one | Since 0.2.1 trailing bytes are fine and a decoder warning fails the picture |
| A job whose target is its source | Would have overwritten the original (the module never sends such a job) | Refused |
| A pipe or other special file as a source | Blocked the whole run | Refused without blocking |
| A lone picture stopped by the run's time limit | Was marked "not worth it" and not tried again until its original changed | Handed over again, no marker |
| Priority rule and font preloads | The first rule gave no priority on a page that named `fetchpriority` anywhere; a theme that preloads fonts with it switched the rule off | Only a picture's own `fetchpriority` or an image preload counts |
| WebKit in the test | Fetched each lazy copy twice | Open: not seen in other engines, real Safari not checked |
| A theme rule that targets a picture as a direct child | Loses its match when the picture is wrapped | Open: opt out with `data-rustprism-skip` |
| A folder protected only by a web server rule | Its copies under `media/optimized/` are not protected by that rule | Documented: mirror the rule |

After the stricter checks of 0.2.1, the old and the new program were run over the same 1,500
pictures of the real shop: every picture got the same outcome.

### A Hyvä storefront in worker mode (0.4.11)

Checked on a shop with the Hyvä default theme, served by a long-running PHP worker, with sample
products: home page, a category page and a configurable product page in Chromium, Firefox and
WebKit. Every media picture of the three pages was loaded as a copy (AVIF; 4 to 14 requests per
page and engine, depending on what the engine loads late), none twice, none broken; the first
picture of the main content had its priority and the later ones loaded late. The pictures the
gallery shows at first are plain images of the page there, so they are wrapped like any other.
Not covered on such a storefront: pictures its scripts set later (the gallery after an option
changed it, the lightbox), which stay originals. After page output was switched off and the caches
cleaned, the next page was still rewritten: lazy loading and the main picture first are settings of
their own that work without copies, and stay on unless switched off themselves. Switching off every
change to pages takes all of them (see "Switching off, and deleting the copies").

## Not tested

- Real Safari, on a desktop or a phone.
- Lazy loading on a shop with no other extension that sets `loading` (unit tests only).
- A product listing page for the width estimate.
- The ARM build on a real shop (it is built and its tests pass).
- AVIF over a shop of several hundred thousand pictures (a whole pass over 46,000 is measured; see
  the default of both formats).
- For the resize part, what its section lists under "Not proven".
- A JPEG cut exactly at a scan boundary is not detected as damaged.
- Pure-noise pictures can use more memory than their weight (AVIF by up to a quarter).
