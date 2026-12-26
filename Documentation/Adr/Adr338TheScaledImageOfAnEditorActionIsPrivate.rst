.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _adr-338:

======================================================
ADR-338: The scaled image of an editor action is private
======================================================

:Status: Accepted
:Date: 2026-12-26
:Amends: :ref:`ADR-235 <adr-235>` (the scaled image was kept in the folder for processed files)
:Authors: Lufox Digital GmbH

Context
=======

:ref:`ADR-235 <adr-235>` scales an image with TYPO3's file processing. That keeps the
result in the folder for processed files, ``fileadmin/_processed_/``, which has to be
public for the images of the pages. The scaled image lay there also for a file that the
web server does not hand out, because an administrator blocked its folder. The name of
the file is hard to guess. Core removes it only with a change of the original, for
example when that is replaced or deleted.

Decision
========

**Core converts, and the result goes to a private folder.**
:php:`PrivateImageConverter` asks core's task for the format and calls core's
:php:`GraphicalFunctions`, as the file processing does. Core builds the same command.
Only the output goes to a folder of its own in ``var/transient`` instead of
``typo3temp/assets/images/``, which is public too. The folder is removed as soon as the
image is read, also after an error.

**What is sent stays the same.** The original is read when core makes no new image, and
the result is measured as before. A functional test compares the bytes with those of
:php:`File::process()` for each kind of file.

**A JPEG that was a transparent image has a white background.** A JPEG has no
transparency, and core shows the colour that the file stores under the transparent
pixels, which is often black. A dark logo could not be seen on it. The parameters for the
background come behind those of core, so an installation that sharpens images
(``GFX/processor_effects``) still does. Every other image over 512 KiB leaves with the
picture that core makes, and a test compares the bytes.

Consequences
============

●● A scaled image is in no public folder at any time, and there is no row in
   ``sys_file_processedfile``.

●  An image that could not be scaled while the image processor was broken is scaled at
   the next run. Core remembered the failed attempt.

●  An image is sent also when core cannot keep the scaled one, for example in a
   read-only storage without a folder for processed files elsewhere. A large image of
   such a storage was not sent. The rights of the user and the excluded folders apply as
   before.

●  A file whose name holds ``*``, ``?``, ``[ ]``, ``{ }`` or ``%`` is copied to the
   private folder first. An image processor can read such a name as a pattern and take
   another file of the folder.

◑  Each run scales the image again. A photo of 12 megapixels took 0.3 seconds with
   GraphicsMagick, measured on 2026-12-26.

◑  A processor that another extension registers for file processing is not asked, and a
   class that replaces core's :php:`GraphicalFunctions` is not used.

◑  Images that earlier versions scaled stay in ``fileadmin/_processed_/`` until the
   original is replaced or deleted, or until an administrator removes them with
   :guilabel:`Remove Temporary Assets` in the :guilabel:`Maintenance` module.

◑  The background stays as core makes it when ``GFX/processor_allowFrameSelection`` is
   off. The parameter would lay all frames of an animation on each other.

◑  A white drawing on a transparent image over 512 KiB cannot be seen on the white
   background.

✕  When the PHP process is killed while it converts, the folder stays in
   ``var/transient``, and nothing removes it by itself. It is not public when the var
   folder is outside of the document root, or when the web server blocks
   ``typo3temp/var`` as TYPO3 asks for.

Alternatives considered
=======================

**File processing, and deleting the result afterwards.** The scaled image would be public
for that moment, and a process that is killed would leave it there. Two runs with the
same image share one file, and the first would delete it under the second. A listener,
such as one that adds a WebP file next to each processed image, would leave its own
copy.
