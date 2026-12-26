.. SPDX-License-Identifier: CC-BY-4.0
   SPDX-FileCopyrightText: Lufox Digital GmbH

.. include:: /Includes.rst.txt

.. _api-vision-service:

=============
VisionService
=============

.. php:namespace:: Netresearch\NrLlm\Service\Feature

.. php:class:: VisionService

   Image analysis with specialized prompts.

   .. php:method:: generateAltText($imageUrl, ?VisionOptions $options = null)

      Request concise alt text intended for screen readers.

      The prompt asks for essential information in under 125 characters.
      Provider output is returned verbatim: length and accessibility
      suitability require review by the caller.

      :param string|array $imageUrl: URL, base64 image data URI,
         or an array of these for sequential per-image requests
      :param VisionOptions|null $options: Vision options
         (defaults: maxTokens=100, temperature=0.5)
      :returns: string|array Alt text or array of alt
         texts for batch input

   .. php:method:: generateTitle($imageUrl, ?VisionOptions $options = null)

      Request an image title.

      The prompt asks for a title under 60 characters. This is a prompt
      constraint; the service does not validate or truncate provider output.

      :param string|array $imageUrl: URL, base64 image data URI,
         or an array of these for sequential per-image requests
      :param VisionOptions|null $options: Vision options
         (defaults: maxTokens=50, temperature=0.7)
      :returns: string|array Title or array of titles
         for batch input

   .. php:method:: generateDescription($imageUrl, ?VisionOptions $options = null)

      Generate detailed image description.

      Provides comprehensive analysis including subjects,
      setting, colors, mood, composition, and notable
      details.

      :param string|array $imageUrl: URL, base64 image data URI,
         or an array of these for sequential per-image requests
      :param VisionOptions|null $options: Vision options
         (defaults: maxTokens=500, temperature=0.7)
      :returns: string|array Description or array of
         descriptions for batch input

   .. php:method:: analyzeImage($imageUrl, string $customPrompt, ?VisionOptions $options = null)

      Custom image analysis with specific prompt.

      :param string|array $imageUrl: URL, base64 image data URI,
         or an array of these for sequential per-image requests
      :param string $customPrompt: Custom analysis prompt
      :param VisionOptions|null $options: Vision options
      :returns: string|array Analysis result or array of
         results for batch input

   .. php:method:: analyzeImageFull(string $imageUrl, string $prompt, ?VisionOptions $options = null): VisionResponse

      Full image analysis returning complete response with usage statistics.

      Returns a :php:class:`VisionResponse` with metadata and usage data,
      unlike the other methods which return plain text.

      :param string $imageUrl: Image URL or base64 data URI
      :param string $prompt: Analysis prompt
      :param VisionOptions|null $options: Vision options
      :returns: VisionResponse Complete response with usage data
      :throws: InvalidArgumentException If image URL is invalid

.. _api-image-downscaler:

Sending a file without its metadata
===================================

.. php:namespace:: Netresearch\NrLlm\Service\Tool\Vision

.. php:interface:: ImageDownscalerInterface

   Makes the data URI that the methods of :php:class:`VisionService` take from an
   image of the file list. The result holds the pixels alone, without metadata such
   as the GPS position of a photo (:ref:`ADR-338 <adr-338>`). No copy stays in the
   installation, so each call scales the image again. Inject the interface.

   .. php:method:: dataUri(File $file, int $maxEdge, ?Area $crop = null)

      Check before the call that the user may read the file.

      :param File $file: The image
      :param int $maxEdge: The longest edge of the result in pixels
      :param Area|null $crop: The part of the image to send, in pixels of the file.
         The crop area of a file reference holds relative values: pass null when it
         :php:`isEmpty()`, and otherwise convert it with
         :php:`makeAbsoluteBasedOnFile()`.
      :returntype: string|null
      :returns: A PNG or JPEG as data URI, or null when the image cannot be
         brought to this size and format. Do not send the file itself then.
