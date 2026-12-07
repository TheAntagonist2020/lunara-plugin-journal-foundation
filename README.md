# LUNARA FILM Journal Foundation

The Foundation owns the `journal` content model, the Journal editor fields, the WordPress Control Plane, validation and the Fast Journal Desk. Standalone Lunara Film Dispatch connects to Foundation for automated draft collection.

## Automatic publication lane, delivery log and pulse (1.7.0)

1.7.0 is a follow-up to 1.6.0. The field layer and the editor box are those of 1.6.0, with the same meta keys, stored shapes and form field names. No Journal entry could publish without one click per post. 1.7.0 adds a lane that publishes Dispatch drafts by policy. It ships as a dry run. It publishes nothing until the owner switches it on.

**The switch.** *Control Tower* in wp-admin shows the section **Automatic publication**. It needs `manage_options`. Each form has its own nonce.

- **Mode** (`lunara_journal_autopublish_mode`): **Off** does nothing. **Dry run** is the default. It decides and logs, and publishes nothing. **On** publishes. A stored value that is none of the three counts as a dry run.
- **Floor** (`lunara_journal_autopublish_floor_id`): a draft with this ID or a lower one is never eligible. The floor is set once, to the highest Journal ID that exists: on activation, on the first admin or cron load, on the first run, or when the mode is first saved. So no draft that existed before the lane was set up can go out. **Move the floor to now** sets it again. While the floor is unset, no draft is eligible.
- **Author** (`lunara_journal_autopublish_author`): used when a draft has no author and that user can publish. Otherwise the author of the newest published entry that has one is used.
- The same screen shows today's count against the cap, the minutes since the last publication, the next allowed time, a plain **Why nothing published** list, and the last 25 log rows. `GET /lunara/v1/journal/app/publishing` returns the same under `autopublish`.

**When it runs.** `Lunara_Journal_Autopublish::run()` runs in the hourly delivery tick, inside the delivery lock. One tick handles at most one entry, whatever the lane. What a person approved goes first. A timed delivery goes once its time has passed, because its approval can end before the next tick. From 10:00 site time a reserve item goes next: one on a day on which no person has published, inside the shared cap and spacing. An entry of the automatic lane does not use up that day, so an approved article is not left waiting behind drafts nobody read. The automatic lane goes last. When a delivery is refused, the automatic lane still gets the tick.

**A draft is eligible only when all of this holds.**

- It is a `journal` post with status `draft`, and its ID is above the floor.
- Dispatch filed it: `_lunara_dispatch_run_id` is present.
- `_lunara_dispatch_publish_gate` is an array and its `passed` is exactly `true`. A failed gate is logged with the names of the checks that failed.
- It is not a source packet: no `_lunara_dispatch_source_packet`, provider not `source_packet`, no `<!-- lunara-source-packet -->` marker and no editorial brief line in the body.
- It is not a cadence or local-composer draft.
- It is not quarantined, not rejected, not on hold and not locked.
- Dispatch generated it within the last 36 hours. The time is `_lunara_journal_generated_at_gmt`, then `post_date_gmt`, then `post_modified_gmt`. A draft with no readable time does not publish.
- The validator reports no error. A validator warning about the copy blocks. A warning about the image does not.
- The copy does not open with model working notes.
- An earlier attempt that did not publish is not repeated.
- It was never public. An entry that was published and then pulled back to draft, or trashed and restored, is never published again by the lane (`published_before`). Only a person may put it out again. The mark is `_lunara_journal_autopublish_withdrawn`, the published record `_lunara_journal_published_at_gmt`, or `journal_status = published`.
- No person has taken it. A draft with a reserve or schedule approval from the Journal Desk belongs to that delivery (`human_delivery_pending`). When the approval is removed, the draft stays with the person: it was opened in the Journal Desk to approve it (`opened_by_person`).
- Nobody saved it after the gate check. The verdict covers the text Dispatch filed. Any later save voids it (`edited_after_gate`): a save of the post, which moves `post_modified_gmt`, and a save of fields or of the picture through the bridge or the Journal Desk, which writes `_lunara_journal_last_edit_gmt`. A later validate or mark-ready call does not hide it. A person can publish the edited text by hand. Dispatch does not save a draft after it files it, so there is no allowance. The gate time is `checked_at`. When it is missing, ahead of the clock, or more than an hour after the generation time, the generation time is used instead. So a new verdict covers an edit only when it comes with a new filing.
- Nobody typed in it without saving. Dispatch files drafts with no author, so WordPress keeps what a person types in the editor in an autosave revision and leaves the draft as it was. An autosave of the draft that is newer than the gate time counts as an edit (`edited_after_gate`). Preview from the editor writes the same autosave for such a draft, so a draft a person previewed there is left to that person too.
- It is not open in the WordPress editor: the edit lock is older than 15 minutes. WordPress renews the lock while the edit screen is open. The reason is `being_edited`.
- No person opened it to work on it. Opening a draft in the Journal Desk, or through the bridge workspace route with a key that can save, leaves `_lunara_journal_desk_opened`. Neither route can say when the work ends, and unsaved work lives only in that browser or conversation, so the mark does not expire: the person publishes, reserves or rejects the draft (`opened_by_person`). A key that can only read leaves no mark.
- It is not a copy. A draft that carries the `_lunara_dispatch_idempotency_key` of an older Journal post was made by a duplicate tool, and the gate verdict is the original's (`copy_of_filed_draft`). When every older post with that key is in the trash, Dispatch filed the story again after a person trashed it. That draft has its own verdict and is still left to a person (`earlier_draft_trashed`).

**Limits. Each one counts every published Journal entry, whatever path published it, and every entry the lane itself put out, also after a person pulled it back.** A withdrawal is read from the log. It never gives the slot or the spacing back. This holds for entries of the lane. A reserve or timed entry was approved by a person and is counted while it is public; when a person pulls it back, its slot is free again.

| Limit | Default | Filter |
| --- | --- | --- |
| Entries per site-local day | 3, kept between 1 and 6 | `lunara_journal_autopublish_daily_cap` |
| Minutes since the newest published entry | 180 | `lunara_journal_autopublish_spacing_minutes` |
| Site-local hours | 08:00 to before 22:00 | `lunara_journal_autopublish_window_start`, `lunara_journal_autopublish_window_end` |
| Draft age in hours | 36 | `lunara_journal_autopublish_freshness_hours` |
| Minutes a save may follow the gate check | 0, kept between 0 and 120 | `lunara_journal_autopublish_edit_grace_minutes` |

**The image rule.** The lane may publish an entry with no picture. It never publishes with a picture that a guard rejects. Before publishing it asks the plugin's image guard, then the theme's `lunara_featured_image_guard_reason()` when the theme provides it. A rejected picture is unlinked from the entry and stays in the media library. The log row records why, and `_lunara_journal_autopublish_detached_image` remembers which attachment it was.

**The publish itself.** The lane calls `Lunara_Journal_Fast_Desk::publish_automatic()`. It shares the end of the manual route: state refusals, the validator, the status change, the readback and the published record. It does not read the Control Plane flag `chatgpt.may_publish` and it needs no per-request confirmation. That flag still governs the ChatGPT bridge route. The lane has its own switch, the mode.

- Just before the publish it sets `_jetpack_dont_email_post_to_subs = 1` and `jetpack_publicize_feature_enabled = 0` again. The filter `lunara_journal_autopublish_announce` returns `true` to skip that.
- On success the entry reads `journal_status = published`, `journal_ready_for_review` is cleared, and the bridge log gains a `publish` row. The actor is `Lunara Film Journal Autopublisher`. It is never written to `journal_human_reviewer`.
- After the call the lane reads the post again. When it is not public, the row is `reverted`, with the reason from `_lunara_publish_guard_reason` when the theme left one. A reverted publish does not count toward the day.

**The log.** `lunara_journal_delivery_log` holds the newest 200 rows and is not autoloaded. A row has the GMT time, the post ID, the title, the decision (`published`, `would-publish`, `skipped`, `reverted`, `failed`), reason codes, the mode, and the day counts. One row is written per decision that changes state. A tick writes at most one `skipped` row, for the draft closest to eligible, and does not repeat a skip that matches the newest row. A dry run counts what it would have published toward the cap and the spacing, so its log reads like a real day.

**Also in 1.7.0.**

- **One delivery per tick.** A cadence draft with the hold lifted used to go out three at a time. Now one goes out per tick, 180 minutes after the newest published entry, inside the shared daily cap. Two timed items due at once go out on two ticks. The hold keeps its meaning for cadence drafts.
- **Final gate.** The publish routes and the reserve and schedule approvals refuse a rejected entry, an entry on hold, a quarantined draft and an unwritten source packet. Each answers 409 with a message that says what to do. A person may still publish a packet they rewrote.
- **A turned-back publish says why.** `lunara_publish_readback_failed` now carries the theme guard's reason.
- **One publish handler.** 1.6.0 set `journal_status` to `published` and cleared the ready flag on any publish of a Journal entry. 1.7.0 keeps the rule. The handler is now `Lunara_Journal_Autopublish::mark_published`, the only one on `transition_post_status` for this; `Lunara_Journal_Fields::mark_published` is gone. The state is set again after the editor box has saved. An entry that leaves the published state gets `_lunara_journal_autopublish_withdrawn`, and the automatic lane never publishes it again. The bridge publish route clears the ready flag itself and writes `journal_human_reviewer` only for a person or the bridge.
- **A public entry is not judged as a draft.** The image revalidation and the Needs Attention check skip an entry that is public. An entry the lane publishes without its rejected picture keeps its validation verdict and raises no draft alarm. `Lunara_Journal_Validator::validate_post()` takes a third argument: with `image_optional` a missing or unusable picture is a warning. Only the automatic lane passes it.
- **The lane sees an edit.** A bridge update that saves a field, and a Journal Desk save of a picture or its description, write `_lunara_journal_last_edit_gmt`. Opening a draft in the Journal Desk, or through the bridge workspace route with a key that can save, writes `_lunara_journal_desk_opened`. 1.6.0 does not read either key.
- **Public pulse.** `GET /wp-json/lunara/v1/journal/pulse` needs no login. It is cached for 60 seconds and sent with `Cache-Control: public, max-age=60`. It holds only: `foundation_version`, `fields_native`, `acf_loaded`, `autopublish_mode`, `floor_id`, `cadence_hold`, `published_today`, `daily_cap`, `last_published_at`, `newest_draft_at`, `drafts_last_24h` (entries of the last 24 hours that are still drafts), `filed_last_24h` (entries Dispatch filed in the last 24 hours, in any status), `eligible_now` (in a dry run this includes the drafts the dry run already logged), `next_allowed_at`, `last_decision` (a decision and reason codes), and `delivery_next_run_at`. Times are GMT ISO 8601, or empty. Other plugins add their part through the filter `lunara_journal_pulse`. Only the contracted `dispatch` part is kept, cut back to `version`, `enabled`, `last_run_at`, `last_run_status`, `last_error_code` and `drafts_today`. No title, name, link or message leaves the route.
- **The worker stays on the clock.** `lunara_journal_delivery_tick` (hourly) is scheduled on activation. When it is missing it comes back the next time the plugin loads in the admin or in cron. A front-end request still schedules it only after a delivery was approved.

**Stored data, next to 1.6.0.** Nothing 1.6.0 wrote is converted, and no key changed its shape.

- The Journal fields, the two source shapes, `_lunara_journal_delivery`, `lunara_journal_delivery_active` and `lunara_journal_delivery_result` are read and written as in 1.6.0. The bridge and ingest still store text with its backslashes.
- New options: `lunara_journal_autopublish_mode` (default `dry-run`, also when the option does not exist), `lunara_journal_autopublish_floor_id`, `lunara_journal_autopublish_author`, `lunara_journal_delivery_log`. New transient: `lunara_journal_pulse_v1`.
- New post meta: `_lunara_journal_last_edit_gmt`, `_lunara_journal_desk_opened`, `_lunara_journal_autopublish_attempt`, `_lunara_journal_autopublish_detached_image`, `_lunara_journal_autopublish_withdrawn`.
- No new cron hook. `lunara_journal_delivery_tick` is now also scheduled on activation and on an admin or cron load.
- An entry published under 1.6.0 reads `journal_status = published`, so the lane counts it as public before and leaves it alone. A draft that exists when the floor is first set, on activation or on the first admin or cron load of 1.7.0, is at or below the floor.

**Cron hooks.** `lunara_journal_delivery_tick` hourly, the worker. `lunara_journal_delivery_due`, one single event per timed item. `lunara_journal_cadence_tick` every four hours (`lunara_every_4_hours`), asks Dispatch to file cadence drafts. `lunara_journal_notion_sync` and `lunara_journal_automation_send_event`, unchanged. `lunara_journal_dispatch_scan` stays unscheduled. Deactivation clears all of them.

Contracts: `tests/autopublish-runtime.php` boots the plugin and drives the real tick with an injected clock. `tests/cadence-runtime.php` and `tests/publishing-runtime.php` cover one delivery per tick and the approval refusals.

## Native Journal fields, no field plugin (1.6.0)

Foundation 1.6.0 registers the Journal fields through WordPress and activates without ACF or ACF Pro.

- **No required plugin.** The `Requires Plugins` header is gone. The plugin registers no field group and hooks no field-plugin action. It never calls `get_field()` or `update_field()`.
- **Field storage.** `Lunara_Journal_Fields` defines the Journal field labels, types, choices and editor permissions. `Lunara_Journal_Fields::get( $post_id, $name )` and `::set( $post_id, $name, $value )` read and write WordPress post meta.
- **Existing entries stay readable. Nothing is migrated in bulk.** Scalar fields keep their meta keys and values. Source items have two stored shapes. Older entries hold a row count in `journal_source_items` plus one meta row per sub-field (`journal_source_items_0_source_url` and so on). Newer entries hold one array. `get()` returns the same list of rows for both. `set()` writes one array and deletes that entry's old rows and their `_journal_source_items*` reference rows. An entry changes shape only when its sources are next written.
- **Rollback.** The old repeater expects per-row storage. If a rollback needs the old source editor, first export any source lists edited since the release and restore them to the per-row format.
- **Native editor box.** The Classic Editor shows *LUNARA FILM Journal Editorial Control* with the same seven tabs: Editorial, Sources, Film Context, Dispatch / ChatGPT, SEO / Social, Image, Validation. Server-owned fields are shown as read-only text. Validation Status is now read-only too, because only the validator writes it. Sources are up to six rows with Add Source and Remove source. A side box shows the Control Plane provenance.
- **The box saves only its own form.** The bridge, the Journal Desk and the delivery worker also save Journal entries, with no form. The save handler returns unless its own nonce was posted, then checks the nonce, the `edit_post` capability, autosaves and revisions. A save with unchanged values writes nothing.
- **Primary section.** Choosing a Primary Journal Section sets the Journal Section term to it. When the select is left alone, the field follows the Journal Sections box. The term and the `journal_primary_section` meta always agree.
- **Field map key.** Ingest and the bridge accept the field map as `fields`. The older key `acf` is still accepted, and `fields` wins when both name a field. Responses keep the `acf` key so existing clients keep working. The schema route adds `writable_fields`.
- **Health.** `GET /dispatch/health` adds `fields_native: true`. `acf_available` stays for older clients and reports whether `get_field()` exists. Nothing depends on it.
- **Public routes.** Journal uses the theme's archive, feed, comment and tag support. The scoped Journal REST routes serve editorial metadata and provenance to authorized callers. The WordPress core REST routes serve the public post data.
- **Plugin copies.** Before activating this release, verify that WordPress has only one active Journal Foundation copy. When a current copy detects that another copy started first, the admin notice identifies both folders and versions.
- **Deactivation** now clears every cron hook the plugin schedules: `lunara_journal_dispatch_scan`, `lunara_journal_cadence_tick`, `lunara_journal_delivery_tick`, `lunara_journal_delivery_due`, `lunara_journal_notion_sync` and `lunara_journal_automation_send_event`.

A pending delivery approval covers one exact saved revision. Rewriting an entry's source list changes that revision, so the approval lapses and the entry needs approving again.

Contracts: `tests/fields-native-runtime.php` boots the plugin with every field-plugin function replaced by a tripwire that throws. `tests/journal-meta-box-ui.test.cjs` covers the tabs and the source rows. `tests/release-contract.php` reads the plugin header the way WordPress does and requires that no plugin dependency is declared. CI now also runs `tests/cadence-runtime.php`.

## How the editor box and the field layer save

This is a reference, not a release note. The code for these rules shipped with 1.6.0 and is unchanged in 1.7.0. The 1.6.0 notes above name them only in short.

- **An untouched control is left alone.** The form carries a short digest of what each control showed. A control that comes back as it was drawn, and that the editor did not change, is not saved. So an Update with no edit writes no meta at all: multi-line text keeps its line breaks (a browser posts CR LF, the box stores LF), text with entities such as `&amp;` stays as stored, row-shaped sources stay row-shaped, and a default that a select only showed is not written. Text that starts with a line break comes back with it. A save also cannot undo a value the server changed after the page loaded. A stored list is drawn one entry per line, so an entry that holds a comma stays one entry.
- **One page can save more than once.** Preview in the Classic Editor stores the form and leaves the page open. The block editor posts the box on every save and never draws it again. The digest is from the page load, so the box script marks each control the editor changed (`lunara_journal_fields[_touched][name]`). A marked control is compared with the stored value, also when it is back to what the page first showed. Without the script the digest alone decides.
- **A long-open page still saves.** An edit screen can stay open longer than a nonce lives, and the editor can sign in again from it. WordPress renews its own nonces over the heartbeat (`wp_refresh_nonces`). The box adds its nonce to that answer, and the WordPress script writes it into the field. If the box nonce fails all the same, no field is saved and the reloaded screen says so, with the names of the fields the editor had changed.
- **A refused value is named.** A year out of range, a date in another format, or a web address WordPress rejects (a mistyped scheme) leaves the stored value as it is. The reloaded screen names those fields. An emptied field is an edit and is saved.
- **One edited source row.** When the editor changes the source list, a row that comes back exactly as a stored row was drawn keeps every stored cell. Only a changed or added row goes through the sanitizer. A stored reliability value the list does not name stays while the select still posts it.
- **A length is advice.** Kicker, SEO Title, SEO Description and the X draft show a recommended length and a live count. No control carries `maxlength`, because the browser would then refuse the whole post form for a longer stored value, silently when the field sits in a hidden tab.
- **Primary section.** Choosing a Primary Journal Section sets the Journal Section term to it. When the select is left alone, the field follows the Journal Sections box. The term and the `journal_primary_section` meta agree after a save. One case is left alone: an older entry that has the meta and no Journal Section term keeps the meta through an Update with no edit. The rule lives in the field layer, so the bridge and the Journal Desk follow it too: `Lunara_Journal_Fields::set()` with a section ID also gives the entry that section, and it refuses a value that is not a Journal Section term ID. An entry that already has the section keeps its other sections. The bridge update answers 400 `lunara_bridge_unknown_section` for an unknown section and saves nothing.
- **A failed write keeps the sources.** `set()` removes the old per-row source meta only after it has read the new array back. When the database refuses the write, every old row stays.
- **Published means published.** The editor box does not write back the status it showed while the entry was a draft. The form carries the post status it was drawn with. A form drawn before the publish does not save the workflow status or the ready flag once the entry is public, in the same request or in a later one. The block editor posts the box in a second request, and this covers it. A live entry with no stored status shows Published in the box. Entries published earlier keep the value they have. Nothing is migrated.
- **Text keeps its backslashes.** The field layer expects slashed data, as `update_post_meta()` does. The bridge update and ingest slash a value before they store it, so a literal backslash in a deck or a source excerpt is stored as sent.
- **One section check.** `Lunara_Journal_Fields::is_section_selection()` accepts a Journal Section term ID or an empty selection. The bridge update and the Journal Desk save ask it before anything is written, and answer 400 `lunara_bridge_unknown_section`. A bridge update that carries both `acf` and `fields` is judged by the merged map, and each field is written once.

## Dalton's voice, one story at a time (1.4.0)

Journal drafts did not sound like Dalton. The writer was a small model (GPT-5.4 mini, reasoning off) producing up to three entries in one 2,200-token response, so each landed near 200 words; the prompt described the voice mostly through prohibitions and never showed it; the closing question was asked for in about one entry in three; and a banned phrase only raised a warning. 1.4.0 changes what the model is shown and asked for:

- **Exemplars.** `editorial.voice.exemplars` holds Dalton's own published entries, compiled in full under *DALTON'S VOICE ON THE PAGE* as the target: *Robert Eggers Made a Werewolf Movie in Middle English and I Have Never Been More In* and *Paramount Let Street Fighter Be Unhinged. Thank God.* The prompt forbids copying their sentences, facts, or anecdotes and forbids inventing experiences Dalton did not have. Up to three exemplars; `<em>` only; folded to ASCII (`Lunara_Journal_Voice_Exemplars`).
- **One story per run**, in his guide's Hook / Context / Specifics / Take / Close / Engagement Question shape at 300 to 700 words, with the engagement question on **every** entry. `minimum_words` stays the validator and Desk publish floor (75), so Dalton's own short pieces still publish.
- **Claude.** `Lunara_Journal_Voice_Upgrade` moves the active Control Plane version once, as normal attributed versions (actor `system`): the voice step immediately on any provider, and, as soon as Dispatch has an Anthropic key, provider `claude` with `claude-opus-5` and 16,000 output tokens (Claude's thinking counts against the same limit; every other provider keeps the 2,200 cap). Each step runs once, under a lock, only in wp-admin, WP-Cron, or WP-CLI, and never undoes a later edit. Neither step runs until Lunara Dispatch 3.4.0 is active: 3.3.0 writes three approved pitches in one call and has no Claude stop-reason handling, and the two plugins deploy separately, so either can go live first. Until then, and later until the key exists, Journal screens show a notice saying what the move is waiting for.
- The Dispatch runtime now carries `house_tells` (banned plus cut-on-sight phrases) so Dispatch 3.4.0 can send a draft back once for revision, and every activation flushes the request's cached config.
- Journal Desk revisions on a Claude 5-family model use adaptive thinking at low effort, default server-side fallbacks, 8,000 output tokens, and a 90-second timeout, and report a refusal as a refusal.

Voice lists an editor can shorten (`structure`, `principles`, `exemplars`, and the rest in `Lunara_Journal_Config_Schema::VOICE_LISTS`) now replace the default whole instead of merging by index. Contracts: `tests/prompt-compiler-voice-runtime.php`, `tests/voice-upgrade-runtime.php`, `tests/desk-rewriter-runtime.php`.

## Journal voice lives in the compiler (1.2.14)

Foundation 1.2.14 moves the full LUNARA Journal register into the Control Plane prompt compiler as code-owned defaults: the talk-not-essay register, the standing principles, the flexible structure, headline rules, Not this / This contrast pairs, a drift catalog, a cut-on-sight list of performed-expertise phrases, and the per-entry landing plus engagement question. Before 1.2.14 the compiled prompt carried a one-sentence voice summary and the rest of the voice lived in a Dispatch fallback prompt that never executes while Foundation is active. The new keys sit under `editorial.voice` and are filled from code on every read, so every stored configuration version, including ones created before 1.2.14, compiles with the full voice while keeping its admin-edited summary, refinement note, and banned phrases. The validator reports the cut-on-sight phrases as warnings, never as errors. Contracts: `tests/prompt-compiler-voice-runtime.php` and `tests/validator-house-tells-runtime.php`.

## Journal Workflow handoff and labeled sources

Foundation 1.2.13 contributes a capability-gated **Journal Workflow** destination to Lunara Site Studio when the theme registry is available. The contribution is inert without that registry and always hands administrators to the canonical WordPress tool at **Journal → Control Plane**. Its status is deliberately minimal: availability, validity, last activation time, enabled-source count, and the protected administrative URL. It never returns source URLs or labels, prompts, banned phrases, Notion identifiers, credentials, bridge tokens, raw provider errors, or full configuration.

The Control Plane now edits sources as recognizable labeled rows rather than raw JSON. Each row has an immutable server-owned ID, enabled state, source name, HTTP(S) URL, maximum item count from 1–50, and priority from 1–10. Unsafe schemes, malformed rows, duplicate IDs, duplicate normalized URLs, and out-of-range values are rejected before any immutable version or Notion setting is written. Invalid rows are retained briefly for the submitting WordPress user only. Successful changes continue through the single versioned `create_and_activate()` repository path, and removing a source or restoring a prior version requires confirmation.

## Fast Journal Desk

Use the included OpenAPI schema:

`openapi/lunara-journal-fast-desk.openapi.json`

Authentication remains a separate GPT Action setting. Use the standard Bearer scheme for ChatGPT Actions:

`Authorization: Bearer {ChatGPT Editorial Bridge key}`

The legacy `X-Lunara-Bridge-Token` header remains supported. The key is never stored in the JSON schema, and query-string tokens are rejected.

Consolidated operations:

- `GET /journal/desk` — identity, health, Control Plane summary, Dispatch state, searchable and paginated drafts, attention items, and the recommended next draft. Use `search`, `page`, and `limit` to traverse the complete inventory without oversized responses.
- `GET /journal/desk/drafts/{id}` — complete editing workspace with active editorial rules and current validation, without the full audit log.
- `POST /journal/desk/drafts/{id}/save-validate` — save Dalton-approved fields and run deterministic validation in one call.
- `POST /journal/desk/run-dispatch` — queue a manual Dispatch run asynchronously and return immediately.
- `POST /dispatch/drafts/{id}/mark-ready` — mark a validated draft ready while preserving WordPress draft status.
- `GET /dispatch/drafts/{id}/audit` — retrieve full provenance only when explicitly needed.
- `POST /journal/desk/drafts/{id}/publish` — optional single-entry publish action. It is disabled by default, absent from the standard ChatGPT editor scope, and still requires validation plus explicit confirmation. It answers 409 for a rejected entry, an entry on hold, a quarantined draft or an unwritten source packet.
- `GET /journal/pulse` — public, read-only status as numbers, times and codes. See the automatic publication lane above.

### Dispatch 3.2.5 Hub telemetry

The private Desk and Automation snapshots now expose the same bounded, non-secret Dispatch status contract. The active runtime reports its provider, selected model, 2,200-token output cap, and three-source run budget. The last-run summary reports requested and effective model names, token counts, estimated cost, fallback/error state, processed and deferred source counts, Source Radar count, and source-packet draft count. Usage values that an older run did not report remain `null` and are explicitly marked unreported; a genuine reported zero remains zero. Draft summaries also identify source-packet generation without returning prompts, source bodies, response identifiers, credentials, or API keys.

OpenAI runtime configuration is constrained to `gpt-5.4-mini` or `gpt-5.4-nano`. Existing immutable Control Plane versions are preserved; reading or cloning an older version safely normalizes unsupported OpenAI model names to `gpt-5.4-mini` and caps output at 2,200 tokens.

### Settled validation alert guard

Foundation 1.2.12 prevents a transient validation failure from producing a false IFTTT Needs Attention alert after the draft has already recovered. Validation-origin alerts settle at request shutdown after image sideload and revalidation: Foundation runs the deterministic validator again and queues an alert only if the final stored status is still `failed`, `errors`, or `invalid`. Returning to `passed`, `unchecked`, or any other non-invalid status clears the draft's failure signature. The signature is stored only after cron queueing succeeds and is cleared after queue or delivery failure so a persistent failure can be retried. When a queued post-specific alert reaches WordPress cron, Foundation reads the current stored validation status again and silently skips delivery unless it remains invalid. Dispatch-run failure and connection-test alerts remain independent and are never suppressed by this post-specific check.

## Featured Image Guard

Every Fast Desk draft now carries deterministic featured-image diagnostics.

Hard validation failures:

- no featured image attached
- missing or unresolved media-library attachment
- featured media is not an image
- image URL or dimensions cannot be resolved
- image is smaller than 800x450

Quality warnings:

- image is below the preferred 1200x630 resolution
- aspect ratio falls outside the landscape-friendly 1.50-2.10 range
- attachment alt text is missing

`openJournalDesk` reports compact image status and aggregate image counts. `openJournalWorkspace` returns full dimensions, MIME type, URL, aspect ratio, alt text, hard errors, and warnings. `saveAndValidateJournalDraft` and `markJournalDraftReady` fail when the image is missing or unusable.

## Featured image sideload

Foundation can attach a featured image to a Journal draft directly from a remote image URL, closing the gap where only an already-uploaded attachment id was accepted. This lets the editor choose the image for a story and attach it in the same pass as the writing, so the words and the picture are reviewed together.

Trigger it by writing the post-meta key `_lunara_journal_set_featured_image_url` on a Journal draft, for example through the standard update-post bridge path. Optional companion keys `_lunara_journal_set_featured_image_alt` and `_lunara_journal_set_featured_image_credit` supply alt text and credit; alt text defaults to the entry title when omitted.

On the request that writes the trigger key, Foundation:

- validates the URL (http/https only) and downloads it with `media_sideload_image`
- reuses an existing attachment when the same source URL was sideloaded before
- sets the media-library image as the draft's featured image and reads the assignment back before trusting it
- mirrors the source URL, alt text, and credit onto the `journal_image_*` fields
- clears the Featured Image Guard cache and re-runs validation so the image diagnostics reflect the new image immediately

The outcome (attachment id, dimensions, and any error) is recorded on the draft as `_lunara_journal_image_sideload_result` for inspection. Sideloading only applies to draft, pending, and private Journal entries; published, scheduled, and trashed content is refused. A public `Lunara_Journal_Image_Sideload::sideload_from_url()` is also available for same-process callers.

## Speed behavior

- The default first Journal Desk page is cached for 60 seconds. Search results and later pages are always queried directly.
- Active configuration is cached within each WordPress request.
- Compiled prompts are memoized within each WordPress request.
- Normal workspace responses omit full audit history.
- Manual Dispatch runs are queued in WordPress rather than holding the GPT Action request open during feed, AI, and image processing.

## Access profiles

The `chatgpt_editor` profile has these scopes:

`read`, `update`, `validate`, `mark_ready`, `run_dispatch`, `audit`, `schema`

Existing ChatGPT keys automatically receive the `run_dispatch` scope when the profile registry is loaded. Publishing remains absent by default, but an administrator may explicitly add the `publish` scope to this dedicated profile without granting wildcard WordPress access. Scoped keys do not need to be regenerated.

## IFTTT Pro+ Journal Automation

Foundation 1.2.12 keeps the dedicated `ifttt_operator` profile and private Automation Inbox. IFTTT is transport only: Foundation authenticates each request, deduplicates event IDs, stores a bounded audit history, and keeps WordPress authoritative. The profile may call only the server-enforced draft ingest in addition to its existing capture, run, and notification actions; it still has no read, update, validation, audit, conversion, schema, publication, deletion, or wildcard authority. Draft ingest queues the existing guarded image sideload when an external transport supplies `journal_image_source_url`, so a private draft can receive its source image without media-library or publication authority. Human-readable Feedly publication dates are normalized to the site's database format before strict readback verification. Long unstructured draft copy gains editable paragraph markup without changing its words, and capped WordPress source images request a 1920px derivative while retaining the original provenance URL.

Supported first-release workflows:

- Morning Desk — asks WordPress to compile operational Journal/Dispatch status and queues an allowlisted IFTTT notification.
- Run Lunara — reuses Fast Journal Desk's existing asynchronous Dispatch queue.
- Capture Idea — stores a private Automation Inbox draft.
- Source Radar — stores a private source candidate with its exact source URL. Dispatch can consume only new Source Radar entries through a bounded same-process bridge; successful or editorially terminal outcomes are triaged, while retryable failures stay queued.
- Screening Follow-Up — stores private post-screening notes without creating a public article.
- Needs Attention — emits only for failed Dispatch reports or failed Journal validation.

Generate the dedicated IFTTT profile token from **Journal → Journal Bridge**. Send it only in an `Authorization: Bearer` or `X-Lunara-Bridge-Token` header. Configure outbound IFTTT delivery only through `LUNARA_IFTTT_WEBHOOK_KEY` in `wp-config.php` or the deployment environment; the key is never stored in a WordPress option or rendered in Control Desk.

The IFTTT profile has only three scopes: capture private signals, queue Dispatch, and trigger the allowlisted notification workflow. It cannot read the private inbox or broader Journal audit API, and it can never publish, schedule, delete, change plugins/themes, or change cache/CDN settings. Exact Applet recipes and the activation/rollback gate are in [`docs/IFTTT-PRO-PLUS-SETUP.md`](docs/IFTTT-PRO-PLUS-SETUP.md).

## Safety

The default ChatGPT Editorial Bridge key refuses:

- publish
- schedule/future
- delete/trash
- WordPress post-status changes
- published, scheduled, or trashed content
- external Control Plane activation or rollback

The dedicated publish route remains available only to an explicitly publish-scoped key or a WordPress user who can both edit the selected entry and publish posts. Control Plane publishing is off by default. The automatic publication lane is separate: it has its own mode, ships as a dry run, and does not open this route.

Authentication is header-only. Send access keys with `Authorization: Bearer <token>` (recommended for ChatGPT Actions) or the legacy `X-Lunara-Bridge-Token`; query-string tokens are rejected.

## Legacy migration safety

- Auto-conversion defaults to off and no conversion cron is created during activation.
- Saved-post conversion runs only after an administrator explicitly enables it.
- Bulk legacy conversion requires a read-only preview followed by the exact confirmation phrase shown in WordPress.
- Only IDs preserved in the current server-side preview are eligible for the confirmed conversion.
- The conversion completion marker is written only after the post type change is successfully read back as `journal`.

## Dependencies

- WordPress 6.4 or newer.
- No field plugin. The Journal fields and their editor box are native since 1.6.0. ACF, free or Pro, is not used and may stay inactive.
- Lunara Dispatch 3.2.5 or newer for Foundation 1.2.13 automated OpenAI collection, cost-safe Responses API requests, source-packet fallback, and complete Hub telemetry.
- Journal protocol 1.x compatibility between Foundation and Dispatch.

WordPress remains the authoritative runtime. The private GPT is the daily editorial interface. Notion is optional and is not required by Fast Journal Desk.

## Install order

1. Confirm Lunara Dispatch Automation 3.2.5 or newer is active. When upgrading an older paired stack, disable automated runs until Dispatch has been upgraded first.
2. Replace the existing LUNARA Journal Foundation with version 1.4.0.
3. For production, update the private GPT Action schema using `openapi/lunara-journal-fast-desk.openapi.json`.
4. For staging, use `openapi/lunara-journal-fast-desk.staging.openapi.json` and replace its staging host variable before importing it.
5. Keep the current GPT instructions; the 1.2.13 automation routes are separate from the Journal Editor Action schema.
6. Configure the GPT Action to use Bearer authentication. Existing scoped keys remain valid; reissue a key only if the installation still uses the retired legacy wildcard token.

## Private Journal Desk app (1.4.0)

Open `/journal-desk/` with your existing WordPress administrator login to review drafts, propose revisions, adjust the Journal voice, manage sources, run Dispatch, and approve publication. Add it to your iPhone Home Screen for a standalone view. The same canonical voice powers Dispatch and rewrite proposals. Existing publication gates remain in force. See [Journal Desk installation and verification](docs/journal-desk-app.md).

**Pitches (1.3.2).** With Lunara Dispatch 3.3.0 or newer, the Desk's **Pitches** tab shows the stories Dispatch found while pitch mode is on. Choose Write it (with an optional angle) or Pass, and only approved pitches become drafts in the queue. The tab turns pitch mode on and off, and stores nothing of its own: it reads and decides through Dispatch's pitch routes with your WordPress session.
