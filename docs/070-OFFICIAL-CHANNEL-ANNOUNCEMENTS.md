# Official channel announcements and tutorials — approved 2026-12-21

Three independently reviewed PRs. Preserve CRM campaigns and the existing Sales Bot, Finance, Provider and notification behavior outside the explicitly retired features.

## CHANNEL-01 — connection and intake (current scope)

- Public channel only; trusted Super Admin opens system settings → «کانال رسمی», chooses connect, forwards one original channel post to the private Admin Bot, then confirms the exact server-supplied numeric channel identity and username. Confirmation is private, actor-bound, time-limited, single-use and stale-setting checked. Disconnect also requires confirmation. The default is disconnected.
- Add the Sales Bot to the channel as an administrator with minimum permissions; no posting or deletion permission is needed. The app does not change Telegram membership or publish anything. Register the Sales webhook again with its existing independent secret and URL and new allowed update types; Admin/Deniz allowed updates and pending-update retention stay unchanged.
- Verified Sales channel_post and edited_channel_post updates bypass the private Sales router; the existing receipt mechanism handles retries, only the selected numeric ID and its public username are accepted. No contact/interactions analytics for channel posts. Store only source message ID, first nonempty line (text or caption, max 120 characters), timestamps and revision metadata. No body, attachment, private channel, third-party channel, new worker or dependency. Untitled posts are excluded; clearing a caption hides its former title. Latest read returns at most 10 entries and uses the configured validated public username and original message ID for links.
- Telegram does not provide Bot API channel history or ordinary channel-post deletion updates. Initial import is a root-only ten-minute mode: forward up to ten original posts (text/captions) from the confirmed channel to the Admin Bot; copied messages without channel origin are not accepted, protected forwards may be unavailable. Historical imports never overwrite a live observation. End the mode via back. Deleted posts may remain linked until they age out; if the channel username changes, reconnect it using an authentic forward.
- Additive table and native Spatie setting; before migrations the module remains inactive, old code stays operational. Retain historical channel rows on disconnect or switching channels; other channels' history is excluded from reads. Roll back code without dropping populated tables or settings.
- Acceptance: settings migration, root authorization/revocation, confirmation/replay, authenticated webhook routing, strict channel identity, captions, edits/out-of-order/idempotency, safe empty state, initial import and ten-item ordering. CI is not live Telegram acceptance.

### Operator checklist after approved merge/deploy

1. Run normal production migrations (including Spatie settings).
2. Add the Sales Bot as administrator to the official public channel. Re-register the Sales webhook with `php artisan telegram:webhook:set --bot=sales` using its existing public URL; if a custom URL is in use, supply it explicitly.
3. Admin Bot → system settings → official channel → connect; forward one channel post and confirm.
4. Select historical import and forward up to ten recent text or captioned posts, then exit; publish and edit a test post in the channel to verify real receipt and the ready count. Verify ordinary Sales/CRM routes still work.
5. Do not retire the previous announcement system in this phase.

## CHANNEL-02 — Sales UI (separate approval)

Replace the public announcement entry and screen with «اطلاعیه‌ها و آموزش‌ها», ten direct post links, channel link and back; Rich-first with native fallback, scoped to existing authorized customers. Remove public-announcement presentation only when replaced. No broadcast retirement here.

## CHANNEL-03 — old feature retirement (separate approval)

Retire old Admin public and reseller announcements, after disabling new sends and verifying old queued/in-progress deliveries are drained or resolved. Keep historical data, migrations, unrelated notification paths and independently managed CRM campaigns. Remove obsolete code, routes and tests only after dependency review.

Status: CHANNEL-01 candidate; source CI, deployed migration, webhook registration and live Telegram acceptance pending. CHANNEL-02 and CHANNEL-03 not started.
