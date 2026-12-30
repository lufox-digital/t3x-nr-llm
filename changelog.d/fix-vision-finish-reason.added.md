- `VisionResponse` carries the finish reason of the provider in `finishReason`,
  with the values of `CompletionResponse`, and has `isComplete()`,
  `wasTruncated()` and `wasFiltered()`. A caller of
  `VisionServiceInterface::analyzeImageFull()` can now tell a complete answer
  from one that was cut at the token limit. `null` means that the provider
  reported no reason (#1473).
