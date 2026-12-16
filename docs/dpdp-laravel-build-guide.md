# Step-by-step DPDP implementation for SchoolBackendv5

**Start with Steps 1–3.** Set up a two-school test environment, verify that each request and background job stays in the correct school, and move student documents to private storage. Then pilot notices, guardian verification and withdrawal on one student workflow before extending them to the rest of the ERP.

This guide is the development checklist. Use the [DPDP assessment](dpdp-implementation-plan.md) for legal applicability, exceptions, commencement dates and the full repository findings. File links point to existing code. Proposed tables, routes and commands in this guide are names to use or adapt when building the feature. Confirm the frontend and production worker configuration before applying the changes across schools.

## 1. Set up a safe test environment and get the school decisions

- [ ] Create two disposable school databases using the same database engine and tenant selection pattern as the deployed application. Seed both with the **same numeric** student, parent, teacher, class and section IDs, and give each school distinguishable synthetic names. Include a child with two adults linked, one adult over 18, an unauthorised guardian, and a teacher assigned to only one section. Stub outbound messaging, payment callbacks and file delivery.
- [ ] Point tests at those disposable databases explicitly. [`phpunit.xml`](../phpunit.xml) leaves the database overrides commented out and sets the queue to `sync`. Confirm the database before running migrations or tests that mutate data. Include a queued or worker-mode integration check for tenant cleanup and for events received after a job was queued.
- [ ] Run `php artisan route:list --path=api` in the local environment. Record which routes are public, authenticated, tenant-scoped, support-only or webhooks. Start with login, documents, reports, achievement files, parent profile, assessment and messaging. Record who should be able to read, update, export and delete each resource.
- [ ] Ask the school owner to approve a working register. Start with enquiry and admission, assessment, parent messages, publication of photos, health, transport, fees and staff. For each row record the purpose, fields, legal ground, child/guardian rule, school owner, recipients and retention trigger. Send approval requests through the school's existing process. Keep unsigned decisions marked pending.
- [ ] Confirm who receives privacy requests and incidents for each school, where current public files and backups are stored, which apps collect the data, and which vendors actually process it. The developer can build the controls in parallel. The school must supply the basis, exclusions and retention periods for production use.

**Done when:** the two schools can be exercised locally and the team has an approved scope for the first pilot. Save the route list and role matrix as implementation evidence.

## 2. Fix the school boundary and record authorisation

**First files:** [`AuthController.php`](../app/Http/Controllers/AuthController.php#L38), [`ConnectSchoolDatabase.php`](../app/Http/Middleware/ConnectSchoolDatabase.php#L20), [`api.php`](../routes/api.php#L36), [`jwt.php`](../config/jwt.php#L95), [`QueueWorkerCommand.php`](../app/Console/Commands/QueueWorkerCommand.php), and [`ImpersonationReadOnly.php`](../app/Http/Middleware/ImpersonationReadOnly.php).

1. **Before login:** treat the submitted `short_name` as a lookup key for a known school. Load the school from the server's configured registry, then authenticate in that school's context. Trace the existing SSO and direct login branches. Return a controlled error for an unknown school and replace debugging exits in that path. Issue a school-bound token only after authentication and the school's membership check.
2. **After login:** trace the middleware ordering. For protected requests, accept school context only from a verified school-bound credential and look it up in the trusted registry. In the resolved school, verify the authenticated user is still active and can use the requested role and academic year. Ignore or reject conflicting body/query school fields as appropriate. Scope cache entries and file references to the resolved school. Restore the previous database connection configuration after the request or job completes or fails. Exercise success and failure on a reused worker.
3. **Authorise the resource:** implement reusable Laravel policies or a scoped lookup for parent-to-child access, teacher-to-class/section/subject assignments, administrative roles and restricted data. Apply the check to the actual record before returning, changing, exporting or sending it. When a selected ID lies outside the current scope, use the application's consistent denial or not-found convention, including in bulk requests.
4. **Add the first policy check to the assessment workflow.** In [`getSubjectsAccordingClassMultiple`](../app/Http/Controllers/AssessmentController.php#L7908), validate the submitted class and list of distinct, bounded section identifiers against the resolved school and academic year. Keep the current teacher/year filtering and subject intersection. Then cover marks, student lists and report-card exports, which need an additional per-student or assignment check. Keep subject IDs and names as the response fields for the selected method.
5. **Apply the same boundary to jobs.** For each report or message job, carry a verified school ID and record or export ID. Re-resolve the school inside the worker, reload the authorised data and clean up context even after failure. Distinguish an actor-initiated export from a scheduled school service. Recheck current membership and purpose at execution where applicable.
6. **Review privileged access.** Verify effective token and refresh lifetimes, revocation and logout. Restrict support impersonation to approved schools and narrow views. Record the initiating operator and effective user separately. Check registry fixture provenance privately and coordinate revocation for any real credentials. Switch password-bearing parent messages to approved single-use account activation.

**Done when:** the same ID returns only the current school's record, a parent cannot read a different child, a teacher cannot export an unrelated section, and an alternating two-school worker run uses the correct database after a job fails. Keep existing authenticated report and achievement flows working. An existing achievement test uses `withoutMiddleware()`, so add a separate test with the actual middleware enabled. [Existing achievement tests](../tests/Feature/StudentAchievementErpTest.php#L11)

## 3. Close public access to student files and exports

**First files:** [`StudentAchievementController.php`](../app/Http/Controllers/StudentAchievementController.php#L204), [`GenerateReportCardJob.php`](../app/Jobs/GenerateReportCardJob.php#L44), [filesystem configuration](../config/filesystems.php#L29) and [remark attachment download](../app/Http/Controllers/StudentRemarkCommentController.php#L35).

1. Inventory the output paths and consumers for achievement attachments, generated report cards, health reports, certificates and spreadsheet exports. Verify which paths are exposed by the web server, CDN or storage provider. Route any confirmed unintended exposure through the incident process in Step 9 immediately.
2. Add a private storage location outside `storage/app/public` for student files. For a generated export, keep an opaque export ID and store the school, requester, permitted scope, object key, state, creation and expiry with it. Use independent keys for two schools or sections generating the same report.
3. Change upload and generation paths first in the pilot. Return an attachment or export reference to the frontend. Resolve that reference with a private authenticated download handler that verifies the current school and authority. The existing remark attachment route is a starting pattern. Set download and cache policy appropriate for personal documents.
4. Fix callers that expect a public URL. Copy existing files to private storage in a controlled batch, verify counts and hashes, switch the stored location, and confirm authorised downloads. Gate old public paths and invalidate affected caches. Coordinate timing with the incident lead where immediate containment is needed and preserve evidence if required.
5. Add expiry and deletion for old exports. Add size and content validation and quarantine handling for uploads. Confirm that a revoked user cannot use a stored URL, and that a cached public response cannot return anyone's personal document.

**Done when:** school staff can still use current reports and attachments, unauthorised requests and old public paths cannot fetch personal files, and two concurrent bulk export jobs produce distinct outputs. Public branding assets can remain on their existing public path.

## 4. Create the privacy data model and service boundaries

Ship additive migrations to the pilot tenant first. Reuse existing school, user, student and parent IDs where stable. Resolve a student and an acting parent separately. The proposed names below are implementation choices.

| Proposed table | Minimum fields and storage rules |
| --- | --- |
| `privacy_purposes` and `privacy_notice_versions` | Purpose code, legal ground reference, school/fiduciary, approval and activation dates, notice language, itemised fields and approved immutable notice content. |
| `privacy_guardian_authorities` | Subject ID, verified actor ID, authority type, check outcome, restricted evidence reference, reviewer, verification and expiry times, revocation time. Existing parent allocations are these records' input. |
| `privacy_consent_events` | Subject, actor, purpose, notice version, guardian authority reference when applicable, grant or withdrawal, occurrence time, channel, unique event identifier. Derive current permission from the accepted latest event. |
| `privacy_requests` and `privacy_request_events` | School, verified subject and actor, request type, status, due time, handler, decision and minimal evidence reference. Keep nomination records and proof of later activation under restricted access. |
| `privacy_disclosures`, `privacy_retention_rules`, `privacy_erasure_tasks` | Recipient identity and data shared, purpose and fields, retention trigger, rule version, legal hold status, execution and processor confirmation. Store links or references in place of copies of the underlying content where possible. |

1. Follow the existing per-school migration path. If IDs are reused across databases, include school scope in any shared table, shared job, audit event or object reference. Protect write access to approved purposes, policy versions and verification records.
2. Build services for school-scoped purpose decisions, guardian verification status, consent updates, rights case updates and retention execution. Keep controllers responsible for HTTP validation, policy checks and use of those services. A job that bypasses a controller must still call the applicable checks.
3. Make consent changes transactional and idempotent. Serialize conflicting decisions for the same subject and purpose, or apply a documented monotonic ordering rule. Trigger follow-up work after commit. Immediately before sending or publishing, re-read current eligibility and suppress queued retries that have lost permission.
4. Backfill identifiers and existing links as evidence candidates. Keep authority and consent marked unverified or unknown where proof is missing. Start by producing counts per school rather than editing every historical record.

**Done when:** the migrations apply independently to both school databases, duplicate submissions do not create conflicting grants, and backfill does not turn legacy data into consent.

## 5. Build one complete guardian and consent flow

Pilot **optional publication of an achievement photo**. For this pilot keep the ordinary private achievement record on its separately approved purpose. Apply the same building blocks later to other flows after their legal basis, child rules and relevant exceptions are approved. [Act, ss. 5–9](https://www.indiacode.nic.in/bitstream/123456789/22037/1/a2023-22.pdf) · [Rules 3 and 10–12](https://www.meity.gov.in/static/uploads/2025/11/53450e6e5dc0bfa85ebd78686cadad39.pdf#page=24)

1. Ask the school to approve the exact purpose, whether publication is offered at all, what is published, who can see it, what it is used for and how a takedown works. Agree on notices and language coverage. Use an explicitly optional, initially unselected choice in the parent-facing app.
2. Verify the acting adult's identity and age using a route permitted by Rule 10 and separately verify that they can act for the named child. Use an assisted school process for disputed relationships or incomplete evidence. Store the verification result and minimal supporting reference. For an adult with an applicable lawful guardian, implement the documented Rule 11 verification path.
3. Serve the active notice with an itemised data description, purpose, service or use, privacy contact and links for withdrawal, rights and grievance/Board escalation as applicable. On submit, identify the subject and acting person on the server. Validate current guardian authority and the version shown. Record the decision, then return a receipt.
4. Keep publication behind a second check at the point of execution. On withdrawal, immediately block pending publications and recheck queued work before delivery. Remove the school-controlled public copy, purge caches where applicable, ask processors to stop or remove their copy and record outstanding steps. Apply approved retention rules to any required retained evidence.
5. Handle a parent with two children, two authorised adults, authority revocation, expired notice version, absent DOB, a child turning 18, and files containing more than one identifiable child. Block the pilot publication unless the approved purpose has the required permission for the people it depicts.
6. Expand to admission, readmission, import, health, transport, messaging and other relevant clients. Keep a school-level record of approved purpose-specific exceptions. Prepare the statutory legacy consent notice for delivery as soon as practicable after s. 5(2) commences, and send missing or disputed evidence for review.

**Done when:** a verified parent can see and withdraw the choice for the correct child, a different parent cannot authorise it, and a withdrawal after enqueue prevents the job from publishing.

## 6. Add the learner, parent and staff privacy screens

Build the frontend and Laravel API together. Suggested API shapes are below. Use the project's established URI and response format where it already has a suitable one.

| Example operation | Server rule |
| --- | --- |
| `GET /api/privacy/notices` | Serve only the approved published notice versions for the relevant fiduciary and context. Provide a public route or equivalent channel for notices needed before account creation. |
| `GET /api/privacy/subjects/{subject}/choices` | Return only the authenticated person's choices and those for subjects they are currently authorised to represent. |
| `POST /api/privacy/subjects/{subject}/consent-events` | Accept purpose, displayed notice version, choice and request identifier. Derive school and actor from the session and verify current authority on the server. |
| `POST /api/privacy/requests` and `GET /api/privacy/requests/{case}` | Authenticate and scope the viewer or use assisted verification for someone without an account. Let the requester follow only their own case or an authorised represented case. |
| `GET /api/privacy/requests/{case}/download` | Require current authority and an approved unexpired export. Log the download and apply the private file controls. |

1. Publish each fiduciary's business contact, rights request methods, identifiers needed to verify a requester, and the approved grievance response period, at most 90 days under Rule 14. Add a school office or other assisted channel for alumni and people without an ERP login. Include the contact in rights replies. [Rules 9 and 14](https://www.meity.gov.in/static/uploads/2025/11/53450e6e5dc0bfa85ebd78686cadad39.pdf#page=30)
2. Add request kinds for access, correction/completion/update, erasure, grievance and nomination. Use a restricted case screen with `received → verified → in review → execution → responded → closed`, an assigned handler and escalation.
3. Build access summaries and the applicable details of sharing from approved per-module data sources. Review third-party data before delivery. For corrections, update the authoritative record and refresh derived data, notifications and report outputs as appropriate. For erasure, invoke Step 8 and explain any legally retained categories. Record nomination and verify death or incapacity and the nominee's authority before enabling exercise of rights.
4. Give the school team a dashboard for overdue cases, blocked identity checks, incomplete processors' actions and proof of replies. Test the public and assisted channels as well as the application route.

**Done when:** a parent in the pilot can submit and track a request, staff can review and close it with a recorded reply, and a former student can reach an assisted channel.

## 7. Update each integration and apply the same controls

1. Assign an owner to each of SMTP, SMS, WhatsApp, push notifications, payments, reports, backup storage and remote support actually used by the school. Start in [`app/Http/Services`](../app/Http/Services/), [`app/Jobs`](../app/Jobs/), [`config/backup.php`](../config/backup.php) and [`config/filesystems.php`](../config/filesystems.php). Have the school and ERP owner verify the vendor role, valid processor contract where applicable, processing regions, authorised subprocessors, incident contacts and deletion arrangements. Check transfer restrictions before approving each destination.
2. Review actual outgoing fields, including job serialization, retry errors and callback logs. Use subject and event references in job payloads where possible. Use minimal outgoing messages and direct the recipient to the authenticated portal for the detailed record. Review audience selection and remove unnecessary Aadhaar, health, password, full token and personal payload fields from messages, responses and logs.
3. Add auditable events for privileged access, file downloads, exports, disclosures, changes and vendor actions. Include the school, actor or service, purpose, action, bounded record reference, time and outcome. Restrict and monitor audit storage. Confirm production debug, log redaction, protection at rest and recovery settings with infrastructure.
4. Turn off client-side trackers or advertising uses that have no approved lawful path for children. Review attendance/read logs and bus location against the documented scope of any educational or transport exception before enabling them. Have each school approve new recipients and any changes in purpose or region.

**Done when:** each active integration has an owner, approved fields and destinations, a deletion path and an incident contact, and the team can explain what was shared for the pilot subject. [Act, ss. 8, 9 and 16](https://www.indiacode.nic.in/bitstream/123456789/22037/1/a2023-22.pdf) · [Rules 6, 12 and 15](https://www.meity.gov.in/static/uploads/2025/11/53450e6e5dc0bfa85ebd78686cadad39.pdf#page=26)

## 8. Add retention, erasure and backup recovery

1. Ask the records owner and legal reviewer to give an approved schedule per record family. Start with abandoned admissions, graduated students, marks and certificates, finance, health, transport, photos, messages, exports, failed jobs, logs and backups. Record the trigger, duration, purpose, applicable law, hold procedure and processor. Account for Rule 6(1)(e) and the Rule 8(3) minimum one-year requirement for relevant personal data and logs. See the [retention assessment](dpdp-implementation-plan.md#10-step-8--set-retention-and-implement-erasure) for the treatment of specific schedules and legal exceptions.
2. In Laravel, add an erasure planner that takes a trusted school context, selects records past their approved date, checks current purposes and holds, and writes a dry-run report by record family. Add controlled execution only after comparing the dry run with school records and verifying test output.
3. Implement erasure for eligible database records, generated files, caches, downstream copies and processors. Use transaction-safe changes and idempotent jobs with retry status and external acknowledgements. A processor request remains pending until confirmed. Give staff a way to see which categories were held and why.
4. Schedule the verified command in [`routes/console.php`](../routes/console.php), using the actual deployment's scheduler and queue setup. First run in the disposable schools, then use audit-only mode in the pilot. Scope execution and alerts by school. Review job health and error thresholds regularly.
5. Restore a pilot backup into isolation and reapply approved deletion and revocation records before opening access. Verify restore results, record the backup expiry configuration and confirm that completed deletions do not return to ordinary use.

**Done when:** test evidence shows an expired export removed, a held school record protected, a vendor erasure acknowledged, and deleted records suppressed after an isolated restore. [Act, ss. 8 and 12](https://www.indiacode.nic.in/bitstream/123456789/22037/1/a2023-22.pdf) · [Rules 6 and 8](https://www.meity.gov.in/static/uploads/2025/11/53450e6e5dc0bfa85ebd78686cadad39.pdf#page=26)

## 9. Prepare incident response and run a drill

Set up this process immediately if Step 2 or Step 3 identifies possible exposure. Use the school's incident lead and privacy contact, with an ERP engineering and vendor contact on hand.

1. Create an incident record for reporting source, discovery time, fiduciary awareness time, affected schools and individuals, types of data, actions taken and responsible people. Protect evidence, stop continuing exposure and assess impact. Give staff and vendors a known route for urgent reporting.
2. Prepare templates for an initial Board notice, an affected-person notice and the detailed Board update. Under Rule 7, when applicable, inform affected people and send the initial Board notice without delay after awareness. Send the detailed update within 72 hours of awareness unless the Board allows a longer period upon written request. Check CERT-In and other obligations separately using the assessment. [Rule 7](https://www.meity.gov.in/static/uploads/2025/11/53450e6e5dc0bfa85ebd78686cadad39.pdf#page=26) · [CERT-In directions](https://www.cert-in.org.in/PDF/CERT-In_Directions_70B_28.04.2022.pdf)
3. Simulate a class report shared with the wrong recipient using synthetic data. Confirm that staff can identify affected subjects, find registered recipients, record delivery attempts, revoke file access, assess the notifications and produce the required information within the time limits. Record the drill and close any issues before rollout.

**Done when:** the named school and ERP owners can complete the drill, including coverage outside normal school hours.

## 10. Release in order and collect sign-off

| Change to release | Minimum acceptance evidence |
| --- | --- |
| 1. School and resource authorisation | Tenant and role tests with real middleware, protected routes and worker isolation after failure. |
| 2. Private files and reports | Existing users can download the right files, old public links are gated, caches are cleared, exports are unique, and private download permissions are tested. |
| 3. Privacy tables and pilot workflow | Correct notices, current authority, grant/withdrawal history, and queued publication suppressed after withdrawal. |
| 4. Rights and remaining workflows | Published channels, access, correction, erasure, nomination and grievance cases tested. Each onboarding flow and vendor points to an approved purpose. Legacy notice plan and translations are ready. |
| 5. Retention, incident readiness and rollout | Approved per-school retention, previewed cleanup, vendor confirmations, recovery rehearsal, incident rehearsal, data owner approval and support training. |

1. Deliver additive database changes first. Migrate application callers and data in verified batches. Convert one school at a time and run the relevant acceptance tests before enabling enforcement for that school's live flows.
2. Record release checks per school and keep the old interfaces only as long as needed for a controlled migration. During rollback, suspend affected functions if needed to preserve tenant access safeguards, consent withdrawals, public file restrictions and completed erasures.
3. Assign a release owner and use the compliance calendar in the [DPDP assessment](dpdp-implementation-plan.md#1-calendar-and-legal-applicability). Escalate open production facts or school approvals before signing off. Obtain school/fiduciary approval of purposes, exceptions, retention, notice delivery, response ownership and third-party handling.

### First three tickets to create

| Ticket | Developer task | Completion check |
| --- | --- | --- |
| 1. Two-school tests | Add test data for colliding IDs, login and protected route coverage, and a queued job across both test schools. | Test suite uses disposable databases and catches scope errors on the real request path. |
| 2. Verified school and record access | Trace and fix the school context in auth, middleware and jobs. Add resource policies to the selected assessment route, student records and the highest-risk exports. | School, role and academic-year isolation tests pass. |
| 3. Private student documents | Migrate achievement uploads and bulk report output to private delivery, with checked historical file migration. | Authorised downloads work and public personal file paths cannot serve the migrated records. |
