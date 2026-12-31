- Image analysis sends the temperature of the `VisionOptions` to OpenAI, Claude,
  Gemini and OpenRouter. It was dropped before, so a caller that sets one, or
  uses a preset such as `VisionOptions::altText()`, can get other texts than
  before. OpenAI and Claude models that refuse a temperature still get none;
  Gemini and OpenRouter get the value as given. A call without a temperature in
  its options is sent without one, as before. The manual lists which adapters
  use the temperature and the detail level (#1474).
