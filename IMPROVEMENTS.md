## Improvement Plan: KSTNews24 AI AutoPilot (v2.1)

### 1. Eliminate Broken, Blank, or Template Headlines

- **Root Cause:** When OpenRouter returns empty content, truncated JSON, or echoes prompt instructions like `"Specific Bengali headline based on post"` or `"আকর্ষণীয় বাংলা শিরোনাম"`, the current parser either falls back to generic text or passes malformed fields into `wp_insert_post()`.
- **Strict Quality Gate Before Publishing:**
- Reject any AI output where `title` is empty, shorter than 12 characters, contains ellipses (`...`), or matches known prompt/template phrases (`Specific Bengali headline`, `Bengali Headline Here`, `আকর্ষণীয় বাংলা শিরোনাম`, `ঢাকা: ...`).
- Strip all HTML tags from `title` (`wp_strip_all_tags()`), decode HTML entities, and verify `articleHtml` has at least 120 characters of real Bengali text (excluding tags).
- If validation fails, log `Quality Gate Failed` in the Activity Log and **do not** publish a broken/blank post.

### 2. Pure Bangla Enforcement (No Mixed Multiple Languages in Title or Body)

- **Requirement:** News title and body must avoid mixed multiple languages and contain **pure Bangla language only** (except standard Bengali punctuation and required `kstnews24` tag if needed—or keep title and body strictly Bangla).

- **Prompt & Post-Processing Guardrails:**
- Instruct the model explicitly: write the headline (`title`) and full body (`articleHtml`) strictly in **pure Bangla** (`প্রমিত বাংলা`), converting English names/terms into natural Bangla transliteration where appropriate rather than mixing English sentences/phrases into the news copy.

- Add a PHP language-purity validator (`has_excessive_latin_text()`) on `title` and `articleHtml` (stripping HTML tags and URLs first): if Latin/English letter count exceeds a strict threshold (e.g., > 5 non-tag ASCII letters in title or > 15 in body), reject or re-prompt so mixed-language drafts are blocked.

### 3. Media-Only Gate (Filter Out Posts Without Image or Video)

- **Requirement:** Do not publish text-only news without media—do **not** prompt the AI if a Telegram post has no image or video; filter it out immediately before calling OpenRouter.

- **Pipeline Adjustment:**
- In `run_pipeline()`, check `empty($tg_post['images']) && empty($tg_post['video'])` **right after** the short-text and spam/ad checks—**before** calling `polish_with_openrouter()`.

- This saves OpenRouter free-tier requests and prevents blank/media-less news items from entering WordPress.

- Remove or bypass `generate_fallback_banner()` for standard posts so only posts carrying actual Telegram media (`images` or `video`) proceed to AI rewriting and publishing.

### 4. Standardize Post Author to `"ওয়েব ডেস্ক - প্রতিনিধি"`

- **Requirement:** Every created post should show the author name **`ওয়েব ডেস্ক - প্রতিনিধি`**.

- **Implementation:**
- Create or look up a dedicated WordPress user with display name / nickname **`ওয়েব ডেস্ক - প্রতিনিধি`** (via `get_user_by('login', 'web-desk-protinidhi')` or `wp_insert_user()` with `role => 'author'` or `'editor'`), and pass `'post_author' => $author_user_id` into `wp_insert_post()`.
- Also display **`ওয়েব ডেস্ক - প্রতিনিধি`** cleanly in the article byline block at the top of `post_content` so themes that don't prominently render the author box still show it clearly.

### 5. Multi-API Key Pool with Automatic Failover

- **Requirement:** Support adding **multiple API keys**; when one key hits a rate limit or quota error (`429`, `402`, `401`, or quota/limit message), automatically attempt the next key in the list.

- **Implementation:**
- Store multiple OpenRouter keys in settings (e.g., a newline- or comma-separated textarea `or_api_keys` in **1. Bot Configuration**, while staying backward-compatible with `or_api_key`).
- In `call_openrouter_raw()`, iterate through the active key list (`$api_keys`). If a key fails due to rate limit (`429`), credits/quota (`402`), or invalid/exhausted key (`401`/`403`), log the failover and immediately retry with the next key before failing the post.

### 6. Show / Hide Toggle on All API Key Input Fields

- **Requirement:** In API key input fields, include **Hide / Show** toggle buttons.

- **Implementation:**
- Render each API key input with an adjacent **Show / Hide** button (`type="password"` ↔ `type="text"`) and accessible `aria-label` / button text updates (`Show` / `Hide`) in the **Bot Configuration** UI.

---

## Implementation Sequence in Your IDE

1. **Settings & UI Layer (`get_settings`, `handle_form_actions`, `render_admin_ui`):**

- Replace single-key input with a multi-key list/textarea (one key per line), each paired with a **Show / Hide** toggle button.

2. **Pre-AI Media Filter (`run_pipeline`):**

- Reject posts with neither images nor video before invoking OpenRouter, logging `Skipped (No Media)`.

3. **Key-Rotation Engine (`call_openrouter_raw`):**

- Loop through configured API keys on `401`/`402`/`403`/`429` or quota errors before giving up.

4. **Pure Bangla & Anti-Placeholder Validator (`polish_with_openrouter`):**

- Enforce pure Bangla output, block template/placeholder strings, and verify minimum content length.

5. **Author Assignment (`run_pipeline`):**

- Ensure the WordPress author account **`ওয়েব ডেস্ক - প্রতিনিধি`** exists and assign `post_author` on every created post.
