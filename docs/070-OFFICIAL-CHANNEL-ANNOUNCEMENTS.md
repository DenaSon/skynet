# Official channel announcements and tutorials — approved 2026-12-21

Three independently reviewed PRs. Preserve CRM campaigns and the existing Sales Bot, Finance, Provider and notification behavior outside the explicitly retired features.

## CHANNEL-01 — connection and intake (merged in PR #810)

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

## CHANNEL-02 — Sales UI (operator-approved; candidate)

Replace the public announcement entry and screen with «📢 اطلاعیه‌ها و آموزش‌ها» on both Sales home keyboards. Show it for a configured public channel even with no recorded posts; hide it when disconnected or settings are unavailable. Preserve the first-row buy/services priority, remaining role-specific actions, Sales identity gate, and already-delivered old text/list/detail callbacks. Old detail IDs open the new channel list without reading legacy records.

Present at most ten title-only URL buttons from a single validated channel/post snapshot, newest first, with one direct channel link and back/home. Long button titles are truncated at 64 characters; body content is never copied. Use Rich-first with identical native HTML/keyboard fallback. Missing/invalid/unavailable configuration never exposes arbitrary links, never reads old notices, and never breaks the other home actions. No new migration, dependency, broadcast, Provider or finance operation. Keep the old Admin announcement management, reseller deliveries, data and CRM campaigns intact until CHANNEL-03.

Acceptance: member/reseller home priority and visibility, configured-empty and disconnected states, ten ordered direct links, channel isolation and old-callback navigation, group/inactive/unlinked denial and identical Rich/native URL controls. Before merging the replacement, verify the operator has configured the channel and completed the CHANNEL-01 live checklist; the source CI result alone is not deployment acceptance.

## CHANNEL-03 — old feature retirement (separate approval)

**Subsequent operator-approved CHANNEL-03 candidate:** the historical status checkpoint below predates this phase. CHANNEL-02 source CI passed ([PR #811](https://github.com/DenaSon/skynet/pull/811), [run 50693930126](https://github.com/DenaSon/skynet/actions/runs/50693930126)); not yet merged.

Remove the old Admin Control Panel menu, all legacy management/broadcast callbacks, Admin text/draft handling, Sales legacy read/write Actions and reseller enqueue adapter; delete only tests for removed behavior. Keep the CHANNEL-02 Sales channel UI and old Sales navigation aliases. CRM campaigns, preview/CTA templates, recurring and transactional notifications remain independent and unchanged.

Keep the historical `announcements` migration/table and all delivery evidence. No new migration or dependency. Existing serialized jobs use the shared `DispatchTelegramNotification` class and remain deserializable. A due historical reseller event can be claimed by the existing scheduler or a delayed job, but the sender rejects it before recipient lookup or network access; the job records `unavailable / announcement_retired`. Already sent, uncertain (sending), dead and other terminal rows are not rewritten. Retain the one-shot state fence and explicit manual-retry prohibition for this event, including during a rolling deployment. Never automatically replay or delete an uncertain historical send.

### Required release order and pre-merge checks

1. Merge and deploy CHANNEL-02 (#811) after live CHANNEL-01 acceptance; verify the new menu and real post links.
2. Stop using old Admin announcement actions, including previously opened confirmations. Allow the existing queue to drain; check the read-only count by state in Production:

   ```bash
   php artisan tinker --execute='dump(DB::table("telegram_notification_deliveries")->where("event_type", "ResellerAnnouncement")->selectRaw("state, COUNT(*) AS total")->groupBy("state")->pluck("total", "state")->all());'
   ```

3. Pending, processing and sending must be zero (or individually investigated and resolved with operator approval; do not replay ambiguous sends). Check the deployed web/queue processes are not running old announcement requests at cutover; refresh workers on deployment. Do not clear global notification queues or disable CRM.
4. Merge CHANNEL-03 only after green CI against the intended base and the checks above. Verify the old Admin menu is gone and ordinary Sales, official channel and CRM delivery still work. Code-only rollback retains both schemas and history; do not drop populated tables or requeue retired deliveries.

Acceptance: exact Admin/Sales router isolation, Admin control panel without old announcement management, zero Telegram traffic from stale pending/recoverable reseller events, unchanged terminal/ambiguous evidence, manual retry denied, CRM recovery remains independent. Existing CHANNEL-02 and CRM tests remain required.

Retire old Admin public and reseller announcements, after disabling new sends and verifying old queued/in-progress deliveries are drained or resolved. Keep historical data, migrations, unrelated notification paths and independently managed CRM campaigns. Remove obsolete code, routes and tests only after dependency review.

Status: CHANNEL-01 source CI passed ([PR #810](https://github.com/DenaSon/skynet/pull/810), [run 50692985470](https://github.com/DenaSon/skynet/actions/runs/50692985470)) and merged as `04fabc46`. Deployment, migration, webhook registration and live Telegram acceptance are not independently verified. CHANNEL-02 candidate; CHANNEL-03 not started.
