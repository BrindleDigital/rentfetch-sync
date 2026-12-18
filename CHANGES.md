## 0.16.17

- Automatically select the most recently edited Engrain SightMap with a complete, nonempty unit pricing response. Skip empty delivery maps and failed or incomplete pricing responses, without requiring manual map IDs or configuration permissions.
- Preserve saved unit availability and pricing when no usable map is available. Complete unit lists that explicitly show no availability remain authoritative for sold-out inventory.
- Validate pricing row ownership and duplicate unit IDs before accepting a map. Record attempted map IDs, response statuses, and row counts in property sync diagnostics.

## 0.16.16

- Sync Rent Manager property amenities and unit features. A populated property list replaces existing amenity assignments. Blank or unavailable property lists preserve saved terms. Unit features appear in the existing unit and floorplan displays.
- Reuse terms created by concurrent syncs and verify new assignments before removing stale ones. Report incomplete property updates as partial and preserve unit features when amenity data is missing or malformed.
- Requires Rent Fetch API 0.4.17 or later for the new data. Use Rent Fetch 0.39.17 or later for unit editor controls and correct display of ampersands.

## 0.16.15

- Automatically connect embedded SightMaps to the website's existing Google Analytics or Tag Manager setup, including maps in popups and lazy-loaded content. Load the SightMap SDK only when a map iframe is detected, assign unique IDs, and forward unit selections, filter changes, calculator use, and Apply clicks without exposing API credentials.
- Add a SightMap analytics control under General → Analytics. Honor the master analytics setting, per-map tracking opt-outs, browser privacy signals, and an explicit consent API for site integrations.
- Preserve Engrain's event structure with a `sightmap_` prefix and underscores in place of periods, keeping unit-detail and calculator Apply events separate.

## 0.16.14

- Encode lead-source cookies only once so names containing spaces, such as Social Media and Google Ads, reach form fields and Yardi intact. Keep the same-request PHP cookie value decoded for Gravity Forms consumers.

## 0.16.13

- Pause only RentEGI when its required Rent Fetch Core features are unavailable, preserving saved settings and inventory while other integrations continue syncing.

- Refresh RentEGI configuration and recheck record ownership before deleting unconfigured inventory, preserving changes made while cleanup waits for its lock.

- Remove the retired Yardi Voyager-code converter and its unused settings field.

- Restrict manual property sync and progress to Editors and Administrators with permission to edit the clicked record and its verified parent property.
- Refresh configured-property lists under the execution lock before cleanup, skip obsolete jobs, and remove all owned scheduled work on deactivation.
- Coordinate concurrent accelerated completions with fresh state, durable item results and retries so a completed full run triggers one frontend cache refresh.
- Derive RentEGI availability from published units, including manual attachments and zero counts; retain provider counts and bounded source context in diagnostics. Use targeted identity lookups with duplicate detection.

- Serialize manual, recurring and accelerated property syncs across all active integrations with shared integration/property locks; configured-property cleanup respects the same locks.

- Add RentEGI MITS 5 property, floor plan, pricing and availability syncing through the companion central API proxy. Support recurring, manual and accelerated syncs without storing provider credentials on websites.
- Read unit rent from the RENT charge, validate complete inventory before writing, preserve manual fields/media absent from the feed, and delete unavailable or removed provider records consistently with the other integrations.
- Organize RentEGI fetching, record updates and retirement around a readable main sync function. Move Yardi v2 tour normalization into its own helper file.
- Verify RentEGI metadata writes, finalize property success after dependent saves, serialize overlapping property syncs, and clear withdrawn availability dates.
- Refresh Rent Fetch frontend caches after manual sync attempts or a full recurring/accelerated pass, rather than after individual background properties.
- Clean up unconfigured RentEGI properties and dependent records using the existing integrations' deletion behavior; clear finished progress before returning AJAX success.

## 0.16.12

- Import Rent Manager property marketing descriptions through the new API route. Preserve saved copy on errors or unlisted properties, accept source blanks, and record description diagnostics without blocking inventory sync.

- Requires Rent Fetch API 0.4.12 for description importing. Older APIs preserve saved descriptions while property and inventory syncing continues.

## 0.16.11

- Use Rent Manager's account-default Unit Availability profile for unit eligibility, including prospect reservations, configured status exclusions, and the profile's availability window. Keep lease-derived advertised dates and pricing.
- Use the existing lease calculation only when the central API explicitly lacks the new route or Rent Manager explicitly reports an unsupported endpoint or missing profile. Empty successful profiles are authoritative; request, permission, malformed, and incomplete-response failures preserve unit and floorplan availability.
- Record profile/fallback diagnostics and sync status on the property. The `rfs_rentmanager_availability_profile` filter can select an account-specific API profile.
- Request compact unit details and avoid pretty-printing valid unit JSON to reduce memory use on large properties. Older APIs may ignore the optional compact request without changing their existing contract.
- Requires the companion Rent Fetch API 0.4.9 route for profile availability; older API versions retain calculation behavior during rolling updates. Previously released Sync clients retain their original API contract.

## 0.16.10

- Sync Engrain unit application links from the selected pricing process's Online Leasing resource using the required experimental flag and `sightmap.instances.read-leasing` permission.
- Fall back to Pricing Entries' `leasing_fields.apply_url` or AppFolio's `leasing_fields.application_url` when the leasing resource is unavailable, preserving saved links when neither source provides a usable fallback.
- Respect explicit online-leasing disablement and clear links for units omitted from a complete successful leasing response. Reject malformed or incomplete leasing responses without treating them as authoritative.
- Keep All-In Pricing authoritative for unit availability, so leasing URLs cannot create available inventory or remove units during a pricing outage.
- Include the leasing endpoint in property sync-status reporting, with request failures reported as partial syncs.

## 0.16.9

- Check API access before every Yardi, Entrata, and Engrain property sync, including manual and accelerated runs, so cached credentials cannot bypass a newly applied lock. Unconfirmed access stops that attempt without permanently pausing the site. Rent Manager continues to enforce access through its existing proxy requests.
- Support fresh bootstrap fallback only for older APIs without the access route and new sites needing registration; cached credentials never substitute for a failed access check.

- Place Ajax lock notices at the same WordPress notice anchor as notices rendered on page load, keeping their width and spacing identical.

- Use a pale red sync-quota notice with a plain Ajax access-check link, inline results, and no redirect. Show the quota message immediately when a full sync first discovers an API lock.

- Run full sync now rechecks API access when a local lock is remembered, resumes immediately after a confirmed unlock, and clears the stale quota notice and paused controls without an extra access-check step.

- Show a red sync-quota notice throughout WordPress admin, with support@brindledigital.com for restoring sync access.
- Purge all central API credential caches on locked-site startup and after any in-flight response finishes caching while a lock is detected.

- Honor API-owned Syncing Locked responses across credential requests and all four Rent Manager proxies, including configured local API URLs.
- Persist remote locks, pause the local sync setting, clear all credential caches and fallbacks, and cancel recurring, queued, and accelerated sync work without removing synced data.
- Disable local resume while locked and provide an administrator Check sync access action. A confirmed API unlock leaves syncing paused until explicitly resumed.
- Supports rolling deployment with the API: normal unlocked syncing remains compatible with the previous API. Remote locking and credential-free access checks become available once the API update is deployed.

## 0.16.8

- Stopped retrieving or sending the Brindle Rent Manager partner token. Property, floorplan, unit, and property-list requests now use the company code and property identifiers while Rent Fetch API supplies the shared credential.
- Removed the partner-token requirement from bootstrap and runtime validation, discarded tokens returned by older APIs, and cleaned up previously cached client copies while preserving other integrations' fallback credentials.
- Preserved central site registration and monitoring bootstrap updates for sites using only Rent Manager.
- Requires Rent Fetch API 0.4.5 or later for Rent Manager proxy requests; release both updates together.

## 0.16.7

- Included the current sync pause setting as a boolean `sync_paused` in Rent Fetch API bootstrap requests without changing the setting, sync execution, or credential caching.
- Pause state is confirmed by the signed Rent Fetch monitoring check; unauthenticated bootstrap submissions do not control dashboard alerts.

## 0.16.6

- Stored Yardi unit-level image URLs in normalized `unit_image_urls` post meta for display in the Rent Fetch unit editor.

## 0.16.5

- Synced every Yardi property, floorplan, and unit video or virtual-tour URL into normalized `synced_tours` post meta.

## 0.16.4

- Improved Rent Manager availability by using lease move-in, notice, and expected move-out data instead of relying on current vacancy alone.
- Prevented units with future leases from appearing available, while allowing occupied units on notice to show their expected future availability.
- Rolled unit availability up to floorplans and properties so they remain available whenever at least one related unit has current or future availability.
- Updated Rent Manager base rent calculations to use market rents applicable to the unit's availability date, then future applicable rents, and finally the most recently created rent record when needed.
- Excluded expired historical rents from advertised ranges when current or future pricing is available.
- Hardened Rent Manager syncing against failed, incomplete, or malformed unit and floorplan responses so those responses cannot remove valid synced inventory.
- Preserved the last successful floorplan and unit diagnostics while recording related request failures on the property for easier troubleshooting.

## 0.16.3

- Reconciled Yardi `204` floorplan responses with apartment availability: empty availability removes synced floorplans and units, while available units preserve or create their referenced floorplans and continue syncing safely.

## 0.16.2

- Replaced comma-separated Yardi, Engrain/SightMap, and Entrata property fields with compact, status-colored tags that show matched property names and support individual removal, Copy all, and Clear all actions.
- Added per-property Rent Manager sync toggles and removed disabled properties, floorplans, and units from the site while retaining the API-provided property list in settings.
- Excluded disabled Rent Manager properties from scheduled, accelerated, and direct sync execution.
- Improved Sync settings spacing, alignment, guidance text, accessibility, and scroll behavior, and removed the obsolete Rent Manager requesting-IP notice.

## 0.16.1

- Stored property-level Yardi apartment availability diagnostics for `204` responses and cleared them after a later valid or unchanged response.
- Fixed single-property sync redirects so repeated syncs replace the existing success flag instead of appending duplicate query parameters.

## 0.16.0

- Added complete Engrain/SightMap property syncing, including configuration, scheduled and accelerated sync support, runtime credential validation, and cleanup for assets removed from the configured property list.
- Added structural property, floorplan, and unit syncing with authoritative-response safeguards so failed, denied, malformed, or incomplete requests cannot erase previously synchronized inventory.
- Added unit-level All-In Pricing and availability syncing, with floorplan price ranges, total-monthly-price ranges, availability dates, and available-unit counts derived from eligible units.
- Limited synchronized Engrain Unit posts to units with authoritative availability dates, while allowing dated units without published pricing and normalizing past availability dates to today.
- Added property galleries, floorplan images, property amenities, unit apply links, specials, scoped expenses, security deposits, and pricing disclaimers using shared Rent Fetch fields where supported.
- Added provider-neutral normalized fee summaries and exact all-in monthly totals without persisting unused provider-specific payload data or double-counting synchronized fees.
- Added a reusable paginated SightMap API client, compact endpoint diagnostics, and deletion-safe handling for authoritative empty responses.

## 0.15.8

- Normalized synced unit square footage from Yardi, Entrata, and Rent Manager so empty, missing, and zero values are stored as null instead of `0`.
- Cast positive synced unit square footage values to integers before saving.

## 0.15.7

- Updated the Yardi API key field to use a password-style input.

## 0.15.6

- Fixed Entrata unit cleanup so synced units are retained by their actual `PropertyUnitId` values instead of numeric response indexes.
- Added Entrata orphan cleanup for synced properties, floorplans, and units whose property IDs are no longer configured for sync.

## 0.15.4

- Rejected stale Rent Fetch API bootstrap cache entries when the transient timeout row is missing.
- Validated cached and last-success Yardi bearer tokens before reuse so expired tokens cannot keep syncs failing with 401/null floorplan responses.

## 0.15.3

- Hardened Rent Fetch API bootstrap caching so error responses no longer replace cached credential/token data.
- Added validation for central API bootstrap responses before caching them as successful, including required enabled-integration token fields.
- Cleared cached API bootstrap state and property-limit state before starting an accelerated full sync.
- Reset the in-request API bootstrap cache when clearing bootstrap state.
- Added runtime credential validation so reduced Action Scheduler arguments fail explicitly when provider tokens are unavailable.
- Added safer Yardi floorplan response handling so orphan deletion only runs against authoritative floorplan API responses.
- Tightened Yardi floorplan response validation so malformed non-empty floorplan arrays without usable IDs cannot drive orphan deletion.
- Added safer Entrata and Rent Manager deletion handling so failed, blank, malformed, missing-key, request-error, and non-200 responses cannot delete synced floorplans or units.
- Preserved legitimate Yardi `floorplans: []` cleanup behavior while preventing blank, malformed, missing-key, request-error, and non-200 responses from deleting floorplans or related units.
- Stored property-level Yardi floorplan API diagnostics for failed or explicitly empty floorplan responses.

## 0.15.2

- Improved accelerated sync feedback in the RentFetch admin bar so status messages appear immediately and hidden empty status rows no longer take up space.
- Started the first sync property immediately before handing remaining work to Action Scheduler, improving responsiveness on single-property sites.
- Added clearer accelerated sync progress labels that include the active property identifier.

## 0.15.1

- Hid and disabled full-sync start controls while an accelerated sync is already running.
- Tuned synced-data deletion progress so modal status updates happen in smaller, more frequent increments.
- Cleared completed and cancelled sync/delete status messages more quickly and prevented stale finished statuses from reappearing after page reloads.

## 0.15.0

- Added accelerated full-sync controls that run configured sync targets immediately with a five-worker concurrency limit.
- Added cancellation handling for accelerated sync runs and shared controls for the RentFetch admin bar and Sync settings screen.
- Updated full-sync actions to enable Data Sync automatically before starting so a paused site can be synced in one click.
- Reworked synced-data deletion into a confirmation modal backed by an accelerated queue, progress polling, automatic Data Sync pausing, and safer batched deletion.
- Improved sync status rollups so failed endpoints and partial endpoint responses can be distinguished more clearly in admin status displays.

## 0.14.2

- Staggered scheduled property sync actions to avoid large cold-start bursts when many actions become due at once.
- Reduced scheduled sync action arguments so credentials are resolved at execution time instead of being stored in every action.
- Added single-flight caching for Rent Fetch API bootstrap info to prevent duplicate simultaneous API requests.
- Configured Action Scheduler cleanup to retain completed, canceled, and failed actions for one week.

## 0.14.1

- Added Yardi lease-fee syncing for properties so Rent Fetch can use current lease-fee data provided by the API.
- Improved sync reliability by clearing outdated lease-fee data when Yardi returns an invalid or failed response.
- Updated fee-source handling so empty synced fee payloads do not override existing manual fee settings.

## 0.14.0

- Added monitoring bootstrap support to the existing API bootstrap flow so Sync can pass `site_origin` and cache monitoring verification data without changing the sync credential route.
- Updated API bootstrap persistence so monitoring-related site registration data is stored alongside the existing credential/bootstrap response for downstream polling.
- Added a bootstrap dependency guard so Rent Fetch Sync now stays in safe mode with an admin notice instead of fatalling if Rent Fetch is not active.

## 0.13.0

- Added normalized endpoint-aware sync status metadata for properties, floorplans, and units so status colors no longer depend on parsing raw API responses.
- Added source-aware sync registry cleanup, including cleanup for records switched to manual management and legacy unit `floorplan_source` normalization to `unit_source`.
- Hardened Entrata and Yardi unit failure handling to avoid malformed-payload notices and to fail cleanly when required sync data is missing.

## 0.12.5

- Entrata forms: fixed `createdDate` and event `date` timestamps to use current Mountain Time (`America/Denver`) instead of a fixed UTC offset, preventing future-dated timestamp errors.

## 0.12.4

- Updating hooks to match the new RF pattern for subpages in the General settings.

## 0.12.3

- Security hardening: escaped Rent Manager settings output in wp-admin to prevent unsafe rendering of option values.
- Security hardening: sanitized Rent Manager properties data before storing it, including support for both list and single-object API response shapes.
- Security hardening: removed unsafe HTML concatenation in frontend form submission handling and switched to safe text-node rendering for success/error messages.
- Security hardening: escaped and validated Entrata availability data before rendering date/time UI in the browser.
- Security hardening: sanitized request metadata (`REMOTE_ADDR`, `HTTP_USER_AGENT`) before storing form entry meta.
- Security hardening: added write-time sanitization for externally sourced unit/property/image meta in Yardi/Entrata/Rent Manager sync flows.
- Minor hardening: escaped sync metabox label text output in wp-admin.

## 0.12.2

- Removing unnecessary console logging.

## 0.12.1

- Using our own proxy instead of the RentManager API.

## 0.12

- Adding capabilities to use Yardi's createlead and updatelead endpoints for our native forms

## 0.11.11

- Yardi: Adding office hours on the property level to the sync.

## 0.11.10

- Entrata: improving handling of units when no units at all are enabled for a property
- Entrata; improving our handling (removal) of floorplans that no longer appear in the API

## 0.11.9

- Adding capabilities for annotating when we're receiving 304 responses from Yardi and handling that correctly (by not updating anything)
- Updating the sync to stop asking the user whether to refresh. There's really only one right answer - we'll just do it and then show a notice that it was successful.
- Updating the RentManager sync to remove unit_types that have been removed from the API. This is an issue that became more visible when we added all of our backend debugging.

## 0.11.7

- Adding sync highlighting to RentManager
- Double-checking units to make sure that RM units no longer in the RM API are being removed.

## 0.11.6

- Better checks for whether Gravity Forms is active

## 0.11.4

- Reinstating functionality to delete properties, floorplans and units for Yardi when they don't appear in the box for syncing. This was removed with v1 of the API.

## 0.11.3

- Changing how we treat 204 responses from the Yardi v2 apartmentavailability API.
- Removing stale data from our stored API repsponses for Yardi
- More rubust checks for which specific units should be retained when units are moved between floorplans.

## 0.11.2

- Minor updates to avoid showing two different pieces of data for the "last sync" on the floorplan and unit level. We've changed the name of this over time, and some old data shows in a way we'd prefer it not. This is a minor update that doesn't impact syncing in any way.

## 0.11.1

- Yardi now does not always give us correct information in their apartmentavailability API. It periodically allows this to be accessed, but returns an empty response if we query more than every 15 minutes (or similar). We already avoid making changes to the units when we get empty data back from Yardi, but we previously relied on that data to fix a second inconsistency in the Yardi data, namely that their floorplans API sometimes doesn't give correct unit availability numbers. We're updating to take the number of units we currently have on the site for that floorplan rather than relying on the API for that information (since yardi is rate-limiting that data source).

## 0.11

- Removal of Yardi v1 API legacy code (this shouldn't be running on any site)
- Adding better functionality to clean json that's coming from the various APIs, since Yardi seems insistent on giving us broken JSON (usually quotation marks within JSON values)

## 0.10.4

- Added logging when we don't have required Entrata API information to specify which piece of information we're missing.

## 0.10.2

- Fixing an error with rentfetchFormAjax coming back undefined.
- Adding the ability to log form entries
- Improvements to form error handling (Entrata has a LOT of different ways they return error codes; we found at least four of them through testing, and those have been added to both the frontend and the backend logging).

## 0.10.1

- Updating Rentmanager unit types API endpoint to accommodate their API being broken (they're fixing).

## 0.10

- Removing RealPage
- Adding Gforms integration that allows the cookie value from wordpress*rentfetch_lead_source to automatically be passed into \_every* gravity form entry and notification, if set. Please note that this functionality requires that someone re-save each form again before the field will fully activate.

## 0.9.2

- Adding option to disable transients (just a minor markup change, the actual functionality is in RF)
- Preventing extra queries on every pageload, which should result in performance improvements

## 0.9.1

- Minor update due to version mismatch.

## 0.9

- We found that there are instances on some caching where the lead_source component of the tour and contact forms was getting cached, so we moved the setting of that value to client-side instead, to avoid having that cached.
- Minor fixes to nomenclature (one of the javascript files wasn't named prefixed with rentfetch- which might be confusing for debugging)
- Added debugging to console for the lead source to denote what's being set and the source of that (e.g. "lead_source set to 393 via cookie, etc.)
- Storing all relevant API responses in meta so that we don't have to guess at what the API told us more recently (or more likely, doing manual requests in postman)
- Updating the cookie we use for lead sources to 'wordpress_rentfetch_lead_source' to match existing likely host Fastly caching exclusions.
- LOTS of changes around how we display the sync button, and the information associated with that.

## 0.8.18

- Add cookie-based lead source persistence: the frontend now stores the captured `lead_source` parameter in a sitewide cookie named `rentfetch_lead_source` for 30 days.
- JavaScript now uses the cookie as a fallback when session storage doesn't contain the tracking parameter, ensuring outgoing external links still receive the lead source parameter.
- Shortcode update: `rfs_output_form()` now prefers an explicit `?lead_source` URL parameter, otherwise will fall back to the `rentfetch_lead_source` cookie (which overrides the shortcode `lead_source` attribute if present). This ensures cookie-based values do not overwrite explicit URL parameters.

## 0.8.17

- Compatibility fix: Popup Maker seems to do something a little odd with add_meta_boxes, causing our addition of the units metabox to run before the RF plugin is fully loaded. The result of this is an error on PUM pages on the site, which can be fixed when RFS is disabled. Adding more specific logic to make sure that we're only loading the meta boxes for the units when we're actualy on a units page in the admin.

## 0.8.16

- Entrata forms now uses EITHER the sendLeads or updateLeads API to send in the lead. Now, when someone submits a form, we look use getLeads to figure out if someone with this email address has ever had a lead with this particular property, then choose which API to use and submit it.

## 0.8.15

- Fixing javascript UTC time zone bug that was resulting in us sending the wrong date into the Entrata API (off by 1 day, so we were always sending the _day before_)

## 0.8.14

- Adding labels to the form that display when appropriate for dates/times
- Adding the blaze slider to the dates and configuring that such that it should work across the board on all devices.

## 0.8.13

- Adding the Entrata property codes used into the request to the Rent Fetch API, to allow for easier access for troubleshooting (this was left out in error)

## 0.8.12

- Bugfix: incorrect date handling when pulling in availability for tours from Entrata.

## 0.8.11

- Removing capability for unit editing from core

## 0.8.10

- Minor markup updates to align with new styles

## 0.8.9

- Potential fix for the Entrata forms not properly scheduling an event when one is expected.

## 0.8.8

- More functionality for Entrata forms, changed how we submit tours.

## 0.8.7

- Added numerous new parameters for the form, allowing for more customization of that (confirmation message, redirect url, etc.)

## 0.8.6

- Added more debug information for forms to diagnose issues.

## 0.8.5

- Remove the form on succesful submission
- Move the success message outside of the form
- Better validation for the phone number field
- Fixing timezones in the Entrata display of times for the form

## 0.8.4

- Bugfix: in the Entrata form submission, if the code is 200, the message isn't set. Fixing the exception.
- Hiding the lead_source field in the same.

## 0.8.3

- Adding capabilities for Entrata to use a lead source.

## 0.8.2

- Bugfix: the forms were getting the response code from wp_remote_get, rather than from the response body. We've updated that and fixed a bug related to Entrata's weird need to have us give them the current date and time, but only in MDT, which is curiously not documented within their sendLeads API docs.

## 0.8.1

- Removing availability from floorplans which no longer appear in the Yardi API.

## 0.8

- Adding new capability for sending information into the Entrata API with two new shortcodes and a new form.

## 0.7.2

- Adding ability for the Entrata API to update the availability date on the floorplan level (if this isn't updated in addition to being updated on the unit level then the date-based filtering for the properties fails to work properly)

## 0.7.1

- Improvements to reporting to the RF API.
- Bugfix: we weren't properly reporting to the API when an integration has data, but is not enabled, resulting in data that looks incorrect.
- Bugfix: we weren't reporting Entrata data to the API at all. That's fixed.

## 0.7

- Adding the ability to sync individual properties from the backend on the properties, floorplans, or units pages.

## 0.6.5

- Due to changes in function between Yardi v1 API and Yardi v2 API, we'd missed syncing the availability dates on the floorplan level, which resulted in degraded search functionality in the RentFetch core. This update rectifies that as a hotfix. However, there's new complexity in terms of how we treat waitlisted units, and we'll update that in a later patch.

## 0.6.4

- Add building name and floorplan number to the Entrata sync. This data doesn't appear to exist in the Yardi API, which is sad.

## 0.6.3

- Remove Surecart functionality, as we'll no longer be using them for licensing
- Add ability to build "Apply Now" links for units that link to Entrata's service
- Remove dated units when syncing with the Entrata v2 API.

## 0.6.2

- Adding functionality to allow for automatically removing dated unit data that no longer appears in the Yardiv2 API.
- Fixed php notice.

## 0.6.1

- Removing the option for sync timeline, adding new default at 24 hours with a filter to allow themes/plugins to change it if there's a real need.

## 0.6

- Adding Entrata sync
- Minor fixes to the Yardi v2 API sync

## 0.5.3

- When a floorplan in Rent Manager (unit type, as they call it) has no beds or baths set, we're not going to sync that one down.
- When a unit in Rent Manager has no price set, we're not going to sync that one down.

## 0.5.2

- Add capability to Rent Manager sync to remove properties, floorplans, and units when the associated property is no longer enabled for sync.

## 0.5.1

- Add capabilities for Yardi v2 API

## 0.4.25

- Remove meta for Brindle's API key (we'll pass this in the RF API moving forward, so that we don't need to give it out)
- Fixing several potential fatal errors that can happen if the Rent Manager unittypes or units API calls fail.

## 0.4.24

- Setting the transient after hitting the RentFetch API regardless of whether there's a successful response, as this function can trigger multiple times per pageload (we risk DDOSing ourselves if this isn't done).

## 0.4.23

- Adding information to the RentFetch API (includes some basic site information, along with capabilities of sending back necessary information for syncing for Rent Manager and v2 of the Yardi API).

## 0.4.22

- We don't need as much information as we were gathering. We're removing some of the new fields.

## 0.4.21

- Adding fields for Yardi API v2

## 0.4.20

- Fixing more minor errors in Rent Manager, mainly around the API not returning values that we expect in cases where the client hasn't entered those values.
- Adding capability to detect external IP address using an API for use in RM whitelisting.

## 0.4.16

- Fixing a fatal error when Rent Manager data loads the very first time.

## 0.4.15

- Removing notices for license activation, since that's currently unused (it's coming!)

## 0.4.14

- A few changes to match up with the RF style project
- Rent Manager options added
- Syncing for Rent Manager properties, floorplans (unit types), and units
- Fixing a fatal error when settign saved with Rent Manager disabled
- Code standard improvements
- Getting property images from Rent Manager
- Fix for empty dollar amount on floorplans from Rent Manager

## 0.4.13

- Adding new license levels

## 0.4.12

- Removing unused options for Entrata and Appfolio, since those integrations aren't actually set up yet.

## 0.4.11

- Adding a couple of escapes to the Yardi data when we're saving floorplans.
- Adding an action on plugin deactivation to cancel ongoing sync actions, so that we avoid situations where those actions attempt to run while Action Scheduler is not active.

## 0.4.10

- Adding sync term settings

## 0.4.9

- Add release.json for Surecart
- Update the Surecart WordPress SDK

## 0.4.8

- Bugfix: updating the name of rfs_yardi_delete_orphans to rfs_yardi_do_delete_orphans for purposes of removing this action from the schedule when the sync is paused. This was missed in an earlier update, and the bad thing that could happen here is unexpected reversions to a previous iteration of the property list in certain situations.

## 0.4.7

- Using the 'MadeReadyDate' instead of the 'AvailabilityDate' in RealPage, as those dates match more closly with the RealPage availability site.

## 0.4.6

- Removing test code to sync an invididual property. That really doesn't belong in the core plugin commented out (NOTE: no private data was included in this, just a property ID and the name of the integration; API keys were always stored in the database, and were never in the codebase of this plugin).
- Adding a new RealPage API for units, as the List units API is only showing currently-available units and we want to ensure that we have some future-available units in there as well.
- Reworking all functions related to the updating of floorplans based on the units API information (with the new units GetByProperty API)

## 0.4.5

- Bugfix: Realpage sites with multiple properties could mistakenly see units removed due to a regression in 0.4.3.

## 0.4.3

- Fixing a couple of php notices that could occur on units when no RentMatrix exist in the Realpage sync
- Adding a function to the RealPage sync to check for units that are no longer in the API and delete those

## 0.4.2

- Updating Yardi sync to pull in unit-level amenities

## 0.4.1

- Updating RealPage sync to pull unit information.
- Updating RealPage sync to bubble unit pricing data up to the floorplan level.
- Starting on code standard review.

## 0.4.0

- Adding update capability for the plugin (for Rent Fetch Sync).

## 0.3.5

- Updating prefixes and page names

## 0.3.4

- Fixed an issue where properties, units, and floorplans weren't being properly deleted when the property ID no longer appeared in the settings

## 0.3.3

- Bugfix: The Realpage API returns an array of arrays for units when there are multiple for properties, but inconsistently it returns a single array (not nested) there's just one. This was causing our logic to fail when saving availability data. Added code to detect this and convert it into an array of arrays.

## 0.3.2

- Bugfix: Floorplans not saving their available units when being synced from RealPage
- Bugfix: Floorplans not saving their available units as 0 when there are no units in the unitslist API (null value breaks some searches)

## 0.3

- Adding Surecart functionality

## 0.2

- Adding base functionality for RealPage (floorplans sync, units sync pulls in units but is not yet updating meta information)

## 0.1.3

- Removing a few unused fields from syncing

## 0.1.2

- Fixing a bug where we were reading the old names for some of the options (and therefore it wasn't working)

## 0.1.1

- Adding the tables check, since we need that in this plugin

## 0.1

- Initial version
