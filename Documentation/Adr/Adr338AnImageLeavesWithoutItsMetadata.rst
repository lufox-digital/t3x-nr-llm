.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _adr-338:

===============================================
ADR-338: An image leaves without its metadata
===============================================

:Status: Accepted
:Date: 2026-12-26
:Amends: :ref:`ADR-235 <adr-235>` (an image within the bound was sent as the original file), :ref:`ADR-127 <adr-127>` (one interface joins the API surface)
:Authors: Lufox Digital GmbH

Context
=======

:ref:`ADR-235 <adr-235>` scales an image before it is sent and measures the
result. Core creates a new file only when the size or the format changes. A JPEG
or PNG within the bound left as the original file, with everything the camera
wrote into it: the GPS position, the time, the device, a preview.

The parameter ``-strip`` of the image processor is not enough. It makes core
create a new file, and it removes Exif data. GraphicsMagick keeps the texts of a
PNG file all the same, and a PNG that ImageMagick made from a photo holds the GPS
position there.

Other extensions send images through nr_llm and had the same gap. Each would need
the same code.

Decision
========

**The pixels are listed, not the metadata.** :php:`ImagePixels` copies the parts of
a PNG or JPEG file that draw the image and leaves out the rest: of a PNG the header,
the palette, the transparency, the image data and the end; of a JPEG the frame, the
tables, the scans and the segment of Adobe that says how colours are stored. A kind
of metadata that nobody thought of is left out too, and so is anything behind the end
of the image. A PNG with a broken structure and a JPEG
without pixels are not sent.

**The check stands behind the processing.** :php:`FalImageDownscaler` cuts and
measures the bytes it got, whoever made them: GraphicsMagick, ImageMagick, a
processor of another extension, or core that handed back the original because no
processor is installed.

**Core creates a file for each image**, because it turns a photo upright on the way,
and the direction of a photo is metadata too. A JPEG stays one. WebP and AVIF become a
JPEG, because a photo of 100 KB in these formats is a PNG of more than 1 MB. Any
other file over 512 KiB becomes a JPEG too, except a GIF. The background is white then:
a JPEG has no transparency, and a black logo would stand on black. Everything else
becomes a PNG.

**Other extensions may rely on it.** :php:`ImageDownscalerInterface` is marked
``@api`` and takes a crop area. The caller decides whether the user may read the
file, as before.

Consequences
============

●● The place and time of a photo stay in the installation, whatever the size of the
   file.

●  One place removes metadata for every extension that uses the interface.

◐  WebP reaches the model as a JPEG, and so does AVIF for a caller that allows it. A
   white drawing on a transparent WebP cannot be seen on the white background.

◑  WebP is not sent without an image processor. It left as the original file before,
   with its metadata.

◑  Core does not read the direction of a photo from a PNG or WebP. An upright photo
   that was stored sideways in these formats, with a note about its direction, arrives
   upright and squeezed. Core does the same with such a file on the website.

◑  Colour profiles are left out, and core does not convert the colours. The colours
   of a photo with another profile than sRGB are slightly off.

◑  Without a processor a photo that needs turning is sent as it was stored, because
   the note about its direction is left out. An image with a crop area is not sent
   then, because nothing cuts away the rest.

✕  The two formats are taken apart by about 60 lines of our own.

The images of an A2A client (:php:`A2aFileInputPreparer`) and the documents that a
provider reads natively are not touched by this record.

Alternatives considered
=======================

**The library fileeye/pel.** It reads and writes Exif data of JPEG and TIFF files. A PNG
file would need code of our own all the same.

**Drawing the image again with GD.** The result holds pixels only. GD is a suggestion
of core and not a requirement, and an installation without it would send no image.

**Removing the known kinds of metadata.** Shorter for a PNG, and open for each kind the
list does not name.
