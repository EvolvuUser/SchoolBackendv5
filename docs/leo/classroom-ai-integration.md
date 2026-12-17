# Classroom AI teacher sync

The EvolvU backend exchanges Classroom AI client credentials for a bearer token and uses that token to synchronize a teacher. The teacher signs in on Classroom AI using their synchronized email and Classroom AI password. [Classroom AI OpenAPI specification](https://www.classroom-ai.net/api/v1/api-docs/swagger.json)

## Server configuration

Set `CLASSROOM_AI_CLIENT_ID` and `CLASSROOM_AI_CLIENT_SECRET` in the server environment. In `.env`, put the secret in single quotes so Laravel reads `#` and other special characters as part of the value. Set `CLASSROOM_AI_SCHOOLS` to the comma-separated short codes of schools enabled for this integration. The API base URL defaults to `https://www.classroom-ai.net/api/v1`. Use `CLASSROOM_AI_BASE_URL` and the matching credentials when targeting a different Classroom AI environment.

The route checks that the active school database matches the school in the admin token before sending teacher data. In deployments with a local `ConnectSchoolDatabase.php`, the DEMO branch must compare the school code with `DEMO`. An assignment in that branch sends later school branches to the DEMO database.

## Sync a teacher

Apply the `add_classroom_ai_onboarding_to_teacher_table` migration on each enabled school database. New teacher accounts created by a school admin are marked for automatic sync. Laravel provisions the Classroom AI account once the teacher has a valid profile email and a subject assignment in the academic year being managed. If a sync fails, the next teacher profile or subject allotment save can retry it. Classroom AI reports whether it sent a welcome email.

Use the named Laravel connection when applying this migration from the CLI. For SACS, run the following command.

```sh
php artisan migrate --database=SACS --path=database/migrations/2026_12_16_120000_add_classroom_ai_onboarding_to_teacher_table.php
```

Call `PUT /api/classroom-ai/teachers/{teacherId}` with the school's EvolvU administrator bearer token and `Accept: application/json`. Use the local `teacher.teacher_id` in the URL. The route supports roles `A`, `M`, and `U`.

To decide whether to show the manual **Sync to Classroom AI** button, call `GET /api/sessionData` with the same bearer token. Show the button when the top-level `can_sync_classroom_ai_teachers` flag is `true`.

Apply the `add_classroom_ai_access_to_teacher_table` migration to record the last access state confirmed by Classroom AI. Read `classroom_ai_access` on each row of `GET /api/staff_list` or under `teacher` in `GET /api/teachers/{id}`. Hide the button when the value is `enabled`. A value of `disabled` means access can be re-enabled, and `none` means Classroom AI confirmed there is no account to disable. A `null` value means EvolvU has no recorded confirmation, including for accounts synced before access tracking was installed. After a manual sync, use `data.access` from the response to update the row immediately.

This first-time provisioning request uses an example course code and password.

```json
{
  "status": "Active",
  "planCourses": ["CLASS_10"],
  "planStartDate": "2026-04-01",
  "planEndDate": "2027-03-31",
  "password": "ExampleOnly!438"
}
```

On first sync, EvolvU sends the issued course codes and defaults omitted plan dates to the login session's academic year when a course is known. If the teacher has a different plan window, send both dates in `YYYY-MM-DD` format. On first manual sync without a supplied or pending password, EvolvU generates a setup password when Classroom AI reports that it is required. Classroom AI reports whether it sent the welcome email through `data.emailSent`. Omit `password` on later updates to keep the existing password. The server builds `externalTeacherId` from the school short code and teacher ID, such as `DEMO:7`. It includes the teacher profile and the grades, sections, and subjects from the login session's academic year. The same external ID is used for subsequent access changes.

To let automatic sync supply missing course codes, set `CLASSROOM_AI_COURSES_BY_GRADE` in the backend `.env`. Use each EvolvU school short code and its exact class names as keys. Replace the example value with a course code approved by Classroom AI for that school and grade.

```dotenv
CLASSROOM_AI_COURSES_BY_GRADE='{"SACS":{"10":["VENDOR_APPROVED_CODE"]}}'
```

Use `"*"` as the class key to apply a school-wide fallback. A mapping for a specific class takes priority. The same course applies to any subject assigned to a teacher in a class that uses the fallback.

After a plan validation error, EvolvU retries once with the applicable configured courses and academic-year dates. Explicit values sent in the sync request take priority.

To stop access, submit `{"status":"Cancelled"}` to the same route. `Halted` and `Expired` also disable access. The response under `data` includes the external teacher ID, Classroom AI teacher ID, access state, and whether Classroom AI reported sending email. `access: "none"` means Classroom AI found no synced teacher to disable.

In-app content launch requires a vendor endpoint that accepts a teacher identity, grade, and subject and returns a launch URL. The published specification covers provisioning and access changes. [Classroom AI OpenAPI specification](https://www.classroom-ai.net/api/v1/api-docs/swagger.json)
