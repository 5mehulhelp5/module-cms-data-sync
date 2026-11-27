# 📝 Changelog

## [1.2.0]
### Added
- "Sync All" and the Mass Action run in the background as a bulk action, through the `sutunam.cms_data_sync` message queue consumer, so a large sync no longer ends with a 504 Gateway Timeout. Their result is shown in System > Action Logs > Bulk Actions (and in the bulk action notifications of the admin who started it). A queued sync reads the settings of the default store view's website and replaces the base URL of the default store view, as the admin screen that queued it does.
- A failed operation of the bulk action can be retried from System > Action Logs > Bulk Actions: an operation with failed items keeps only them, so the retry syncs only them; an operation that could not run (remote host unreachable, another sync of the same CMS type running) is retried as a whole.
- The items already queued or running are not queued again: the same "Sync All" is refused, and a Mass Action selection is queued without them (a message tells how many). An open "Pull All" covers every item; an open "Push All" covers only its items not synced yet, so the items created after it was queued, or whose operation is already done, can still be pushed with the Mass Action. A queued request is taken as lost 3 hours after the last activity of its bulk action (its start or the start of its last operation), so a long "Push All" still running is not queued twice. Only one sync per CMS type runs at a time, also with the Sync button of the edit screen: it waits a few seconds for a running sync of the same type, then asks to retry.
- The result message of each operation counts the created, updated, skipped and failed items and lists the errors, in the language of the admin who started the sync (at most 20 different messages; the summary tells how many more are only in `var/log/cms-sync.log`).
- "Debug Log" setting to write the API request and response bodies to `var/log/cms-sync.log`.
- "Maximum Items per Bulk Operation" setting (default 30): the number of items of each operation of the Mass Action and "Push All".
- Sync history: before a pull or a received push changes a CMS page, block or widget instance, its version is kept in the new table `sutunam_cms_sync_history` (only when the sync really changes it). The "Sync History" button of the edit screen lists the versions (date, pull/push/restore, admin user, content; a CMS Static Block widget version also shows the title, identifier and ID of its CMS block, as the widget only stores the block ID) and restores one; the version before a restore is kept too, so a restore can be undone, and a restore that cannot keep it changes nothing. A run (Pull All) keeps one version per item at most. Restoring a page that changes its design needs the "Edit Page Design" right. The versions of a deleted item are deleted. "Sync History Versions per Item" setting (default 3, 0 disables the history and deletes the versions; a lower number deletes the oldest versions). Saves made in the admin forms are not kept.
- Sync history: a push received from the remote host shows the host that sent it and the admin user who pushed, followed by the API user (for example "john (API: sync-user)"). Both hosts need this version; a push from an older version shows the API user only, as before. The host and the admin user are shown only when the API user of the push has the "CMS Data Sync" permission, so another API user cannot record a push in the name of someone else.
- "Skip Unchanged Items" setting (default Yes): "Pull All", "Push All" and the Mass Action skip the CMS pages, blocks and widget instances that have the same content on both hosts and count them as skipped (`Skip - Unchanged`); their media files are not synced again and no sync history version is kept. The Sync button of the edit screen always syncs its item. The content is compared with a hash computed at sync time from the synced fields only (base URL, store view IDs and CMS block IDs do not count), so nothing is stored and a database import needs no extra step. The remote host returns its hashes in its list APIs (`sync_hash`); a remote host of an older version returns none and every item is synced, as before. An item is skipped only when every remote item that its sync would change (same identifier, overlapping store views) has its content, and not after another item of the same identifier was synced in the same operation. The identifiers are looked up in several requests when the list is long; an identifier with a comma is not compared and its item is synced.

### Changed
- The virtual types of the edit screen buttons have the module prefix: `PullBlockButton`, `PushBlockButton`, `PullPageButton`, `PushPageButton`, `HistoryBlockButton` and `HistoryPageButton` are now `SutunamCmsDataSyncPullBlockButton`, `SutunamCmsDataSyncPushBlockButton`, `SutunamCmsDataSyncPullPageButton`, `SutunamCmsDataSyncPushPageButton`, `SutunamCmsDataSyncHistoryBlockButton` and `SutunamCmsDataSyncHistoryPageButton`, so they cannot collide with a virtual type of another module. A `di.xml` or UI form that references the old names must be updated.
- `Helper\ApiConnection` takes a `Magento\Framework\Serialize\Serializer\Json` as a new last constructor argument (injected by DI). A class that extends it with its own constructor must pass it.
- `ApiHelper::$allRemoteBlocks` is renamed to `$allRemoteCms`, as it holds the remote lists of every CMS type (pages, blocks and widgets), not only blocks. A class that extends `ApiHelper` and uses this property must be updated.
- The module requires Magento Open Source / Adobe Commerce 2.4.x and PHP 8.1 or later: the Magento dependencies of `composer.json` now have 2.4 version constraints instead of any version, and `composer.json` requires `php` `>=8.1` (the code no longer runs on PHP 7.4).
- Widget sync needs version 1.2.0 on both hosts: the widget identifier API no longer returns the widget instances of "All Store Views" for a store view filter. A host of an older version that pushes a widget to a 1.2.0 host whose instance is of "All Store Views" creates a second instance for its store views.
- Saving the CMS Data Sync settings restarts the queue consumers (as `bin/magento queue:consumers:restart`), so the queued syncs use the new settings (Overwrite, Skip Unchanged, remote URL, credentials...) instead of the ones read when the consumer started. Cron or the process manager starts them again.
- API requests are logged on one line (method, URL, status, duration) in `var/log/cms-sync.log` instead of the full bodies in `system.log`.
- The requests to the remote host reuse one connection for the whole sync run (Guzzle HTTP client instead of a new Laminas client per request), so a sync no longer opens a new TCP and TLS connection for each item. A connection to the remote host that cannot be opened in 10 seconds fails the request.
- Every item that fails to sync is logged on one line in `var/log/cms-sync.log` (action, type, ID, identifier, store views, reason, requested by), whatever the way it was synced; exceptions are logged with their stack trace. The processors also log to `var/log/cms-sync.log`.
- The remote page and block lists are fetched 100 items at a time, so "Pull All" also gets every item when the remote host enables the Web API input limits, also when its "Maximum Page Size" is lower than 100. A list that cannot be fetched completely is reported as not fetched, so "Pull All" never syncs part of it.
- The module code is in `src/`, as in the other Sutunam modules (Composer autoload updated). Run `composer update sutunam/module-cms-data-sync` to install this version: an installed copy keeps the old autoload paths until then.
- The Mass Action pull no longer overwrites the existing items when "Overwrite Content" is disabled: it is not queued and a message tells why (a request already queued skips them, "Skip - Overwrite disabled"). The Sync button of the edit screen still pulls its item.
- "Pull All" of pages and blocks reads the local items of "All Store Views" once, instead of with one or two queries per remote item.
- Media files: a file that the receiving host already has is no longer downloaded again, also when "Overwrite Content" is enabled and also by the Sync button of the edit screen, which always replaced it. An image changed on the other host under the same name is therefore not synced: rename it to sync it. Each file is downloaded once per sync run, also when several items use it, and a download stops after 30 seconds, so a remote host that does not answer cannot block the sync.
- A push to a remote page, block or widget instance of "All Store Views" (the remote host has no item of the store views of mine) updates it, matched by its identifier, also when other items of mine have the same identifier, instead of failing with "There's other CMS ... affects with the same remote CMS ...". It keeps its store views.

### Removed
- The unused property `$allCmsBlocksRemote` of the block processor (`Model\Processors\Cms\Block`).

### Fixed
- A push that cannot get the configuration of the remote host gives the reason: no access token (wrong credentials), the remote host cannot be reached, or the error of the remote host, for example a remote admin user without the "Stores > Configuration" permission. The README lists the permissions that the remote admin user needs.
- A push refused because of a `<script>` tag tells whether the tag is outside the content (title, meta data...: it can never be pushed) or whether the remote host must be updated to receive it, instead of one message for both.
- The results of "Pull All" have the same format for pages, blocks and widgets (`Pull Block — ID: 12, Status: ...`), so the bulk action result groups them the same way ("Pull Block — Skip - Unchanged (n items, IDs: ...)").
- A pull that updates an item now reports it as updated (`type`), as a push does.
- "Pull All" counts a new item as created when it is saved but its media files fail, instead of failed: the bulk operation is no longer marked as failed, and a retry does not pull every item again.
- Lowering the number of sync history versions with "Use system value" deletes the extra versions, as a lower number does.
- A remote host whose placeholder image cannot be read (timeout, TLS error) is logged at debug level in `var/log/cms-sync.log`, instead of turning the placeholder detection off silently.
- The Pull/Push buttons of the edit screens, the "Pull all"/"Push all" buttons and the sync Mass Actions are hidden for an admin user without the "CMS Data Sync" permission, instead of leading to the access-denied page.
- An error while pulling or pushing one item no longer stops the whole "Sync All" run.
- A widget pulled or received from the remote host now invalidates the layout and block caches, as a widget saved in the admin does.
- A widget that fails to save during a pull is reported as failed instead of updated.
- The Pull button of the widget edit screen now shows a success message, as for pages and blocks.
- Readable error message when the remote host answers with an HTML error page (502, 504).
- Errors when an item has no notice message in "Pull All" blocks, and when a widget to pull or push does not exist.
- The Sync button of the edit screen now shows the error when the sync fails.
- A page that has other versions with the same URL key in other store views can be pushed: only the remote pages of its own store views are updated, instead of failing with "There's other CMS page affects with the same remote CMS page".
- Pulling a page now gets the remote page of its own store views, instead of the first remote page with the same URL key.
- A widget that has another instance with the same identifier for "All Store Views" can be pulled and pushed, instead of failing with "Widget instance store scope does not match".
- A page, block or widget whose content has a `<script>` tag (a review widget, for example) can be pushed, instead of failing with `"content" does not contains valid value`. Only the content of pages and blocks and the parameters of widgets are encoded during the push, so the remote host needs this version too; otherwise the push reports that the remote host must be updated. The remote admin user of the sync needs the "CMS Data Sync" permission on the remote host to send such content.
- A page, block or widget pulled or pushed with a remote item of "All Store Views" only (no remote item for its own store views) is synced with that item, which keeps its store views.
- A page, block or widget of "All Store Views" is pulled from the remote item of a store view when the remote host has no item of "All Store Views", instead of failing with "No remote block found".
- An identifier with characters to encode in a URL (space, "/", "?", "#") is found on the remote host. A block or widget identifier with "/" or "\\" is looked up in the query string (block search, widget list) instead of the URL path, which Apache refuses with "404 Not Found" by default.
- "Pull All" no longer creates a second item for the store views that the pull of an existing item just added to it.
- A host of an older version that pushes a page still updates one remote page only, when the remote host has several pages with this URL key.
- "Pull All" updates a page, block or widget from each remote item that matches it, instead of failing when the remote host has one item per store view of it.
- Pulling a page no longer fails on the URL key when other pages own some store views of the remote page: the page keeps its own store views.
- The Sync button pulls an item from the remote item of exactly the same store views when several remote items match it.
- A failed page, block or widget push shows the reason given by the remote host, and each remote item has its own line in the message.
- Pushing a block to a remote block of fewer store views no longer also tries to create a second remote block for the added store views ("A block identifier with the same properties already exists").
- The "Overwrite disabled on the remote host" notice of a widget push shows the host name, and is shown once.
- The lines of a result message are separated by " | ", and the same message for several items is one line with the number of items and their IDs (for example "Overwrite disabled on the remote host DEV (27 items, IDs: 1324, 1325, ...)").
- A page is found on a remote host of an older version even when it has one page per store view: its page search is used, since its identifier lookup returns only the first page.
- A request to the remote host that gets no response (timeout, connection refused) is logged with its method and URL.
- A new item that "Pull All" could not save is reported as not created, instead of a warning about an ID that does not exist.
- Media files whose name has a space or another character to encode in a URL (`joie 1.png`, for example) are synced, instead of failing with "400 Bad Request".
- No PHP deprecation notice when a synced page or block has no content.
- "Pull All" creates a page or block for each remote page or block of store views when no page or block of its identifier exists yet, instead of only for the first one.
- The Sync button of a page, block or widget reports "Cannot get the store views from remote host ..." when the remote host does not answer, instead of "... store scope does not match".
- A media file that the other host does not have is no longer saved as its placeholder image, which also replaced the existing image of this path when "Overwrite Content" is enabled: Magento answers a missing media file with its placeholder image instead of "not found". The file is skipped and a warning is logged in `var/log/cms-sync.log`.
- Images inserted from the Media Gallery as a resized copy (`media/.renditions/wysiwyg/...`) are synced to the same path, instead of only the original image being copied and the synced content showing a missing image.
- Pushing a page, block or widget of "All Store Views" to a remote host that has one item per store view updates these items and creates an item only for the remote store views left, instead of also creating a remote item of "All Store Views" (a widget shown twice, or a block push ending "Synced with warnings").
- A push that updates some remote pages and creates another one reports both results, instead of only the result of the creation.
- A "CMS Static Block" widget instance synced to the other host shows the same block there: its block ID is replaced with the ID of the block of the same identifier and store views on that host (else of "All Store Views"), instead of keeping the ID of the other host. The block must be synced first; otherwise the widget keeps its block ID and a warning is logged in `var/log/cms-sync.log`. A block inserted with Page Builder in a page or block now also finds the remote block of the mapped remote store views, keeps a block identifier as it is, and two blocks whose IDs swap between the hosts are no longer both replaced with the same ID.
- "Pull All" with a remote page, block or widget of "All Store Views" and local items of store views with the same identifier (and none of "All Store Views") updates the content of these local items, as the Sync button does, instead of creating a local item of "All Store Views" (a page failed with "URL key for specified store already exists", a block or widget was duplicated). A new local item is created only for the store views of the remote host that have no local item of this identifier. A local item of store views that the remote host does not have is skipped ("No store view of this ... on the remote host").
- A widget push that creates the remote instance of the store views left is reported as synced, instead of skipped.
- A push no longer creates a remote item when the remote host cannot be asked for the existing ones (timeout, 502): it fails with that reason.
- "Pull All" updates a widget of "All Store Views" from the remote instance of a store view, instead of creating a second instance shown twice in that store view. Only its content is pulled: it keeps "All Store Views", so it is still shown in the store views that the remote host does not have, and the other remote instances of the same identifier do not replace its content, as for pages and blocks.
- The "Pull All" and "Push All" results count the items skipped on purpose (overwrite disabled) as skipped, instead of 0 skipped or failed.
- French translations of the sync result messages, and the same French message for several items is grouped in the result.
- "Pull All" with remote pages or blocks of store views and a local page or block of "All Store Views" with the same identifier updates the content of the local item from the first remote item, instead of failing with "URL key for specified store already exists" (pages) or creating blocks next to it. The local item keeps "All Store Views", so it is not removed from the local store views that the remote host does not have. Without "Overwrite Content", the local item is skipped and no item is created next to it.
- "Pull All" with a remote host that cannot be reached, or that answers with an error, reports that the remote list could not be fetched, instead of "No ... exists on remote host".
- A failed request of the remote store views or an unexpected answer of the remote host is no longer taken for a missing remote item, so a push does not create a remote item that may already exist.
- A pull or push with "Overwrite Existing Data" keeps the store views of the item that the other host does not have, also when the other item has fewer store views. A block pushed to one remote block keeps the remote store views unknown to the local host, as a page does.
- The error of a widget that cannot be created during "Pull All" shows the reason, and "No theme found for remote theme code" shows the theme code.
- The same Mass Action selection with duplicate or invalid IDs cannot be queued twice.
- An image whose path has encoded characters (`summer%20sale.jpg`) is saved under the name the storefront serves (`summer sale.jpg`). A media path that leads outside the media folder is refused.
- The widget Pull and Push buttons are no longer shown, empty, when the module is disabled, nor on the new widget screen.
- A restore that fails with any error is rolled back and shows an error message instead of an error page.
- The sync history limit refuses a value that is not a whole number of 0 or more (for example with `bin/magento config:set`), instead of deleting the whole history.
- The data patch that sets the widget identifiers ends its setup when there is nothing to update, and no longer logs this case as critical.
- Warning when a block without store view is saved through the sync API.
- The sync history shows the site name of the host that sent a push also when the admin of that host has its own domain.
- A pull from the edit screen or the Mass Action reports that the remote host could not be asked ("Fail to retrieve the remote ... from remote host ...") instead of "No remote ... found" when the remote host does not answer.
- A push no longer creates a page or block on the remote host when the remote search answers without an item list (for example a proxy or maintenance page): it fails as a remote lookup error, and the answer is logged.
- The "Push all" and "Pull all" buttons of the widget grid are no longer shown to an admin user without the "CMS Data Sync" permission.
- An answer of the remote host that is not JSON, or a queued operation whose data is not JSON, is logged in `var/log/cms-sync.log` instead of being ignored silently.
- The sync history list answers "You are not allowed to view the sync history of this item." when the admin user may not see it, and its own message for an invalid item, instead of a message about restoring a version.

### Security
- The remote admin password and the access token are no longer written to the logs.
- Pulling and pushing need the "CMS Data Sync" admin permission, and testing the connection needs the "Cms Data Sync" configuration permission, instead of any admin access.
- Encoded content (a `<script>` tag sent by a push) is decoded only for a caller with the "CMS Data Sync" permission, and logged in `var/log/cms-sync.log`: another API token that can save CMS content cannot use the encoding to bypass the `<script>` filter of the Web API.
- Media files of the remote host are saved only when their extension is one of the "Media Type" setting (default `jpg,jpeg,png,gif`, compared without case), and never as a hidden file such as `.htaccess`: the content of the remote host can no longer write a script or a server configuration file to `pub/media`. A refused file is logged in `var/log/cms-sync.log` and not downloaded.
- The admin token request to the remote host no longer follows redirects, so the remote admin password is never sent again to another URL. The other API requests follow a redirect only on the same host and port (or from HTTP to HTTPS on the same host), never to another host nor from HTTPS to HTTP; a refused redirect fails the request. Set the "Website URL" setting to the final URL of the remote host (for example `https://` instead of an `http://` URL that redirects): the token request, and so "Test Connection", fail with the redirect status otherwise.
- The Pull/Push buttons of the edit screens and the "Pull all"/"Push all" buttons send a POST request with the form key, after a confirmation (the Pull/Push buttons of the edit screens now ask one too, as they replace the content here or on the remote host): the `cms_data_sync/action/sync` and `cms_data_sync/action/syncAll` actions no longer accept GET, so they are protected against cross-site requests also when the admin URL secret key is disabled. A bookmarked or custom link to these actions must be replaced by a POST with the form key.

## 1.1.0
- Publish the module

## 1.0.9
- Update folder structure

## 1.0.7
- Update README with correct structure

## 1.0.6
- Improve coding
- Fix PHPCS issues

## 1.0.5
- Update README.md

## 1.0.4
- Encrypt password in database

## 1.0.3
- Fix PHPCS

## 1.0.2
- Compatible with Magento 2.4.8

## 1.0.1
- Fix missing data tables: `layout_update`, `layout_link`, and `widget_instance_page_layout` when setting module

## 1.0.0
- Initial release of the extension
