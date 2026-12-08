# Student Remark Comments Frontend Integration

Add a **Comments** section to the existing student remark and observation screen. Each remark can have multiple comments, and each comment can have its own attachments. The API records the signed-in user's ID and the creation time for each comment and file.

## Endpoints and authentication

Use the school's existing API base URL and ERP JWT. The paths below include the `/api` prefix. If your API client already includes `/api` in its base URL, use the remaining path.

| Method and path | Purpose | Success |
| --- | --- | --- |
| `POST /api/save_remarkobservationforstudents` | Save a new remark with its optional comments and attachments in one request. | `200` JSON |
| `GET /api/get_remarklistforstudents` | Load remarks and their comments and attachments. | `200` JSON |
| `POST /api/student-remarks/{remark_id}/comments` | Add one or more comments to a saved remark. | `201` JSON |
| `GET /api/student-remarks/{remark_id}/comments/{comment_id}/attachments/{attachment_id}` | Download a comment attachment using its returned `file_url`. | `200` binary file |

Send `Authorization: Bearer <ERP JWT>` on each request. Use `Accept: application/json` so API errors can be handled as JSON, including on download requests. School and academic year come from the JWT. For a saved remark, comment creation and downloads require the account that owns the remark in that academic year. Parent and student accounts have no comment access. Impersonated sessions can read within the token's access scope and receive `403` when attempting to post comments.

## Load and display comments

Read `data` from `GET /api/get_remarklistforstudents` and key each remark by `remark_id`. Use `remark.files` for the existing remark attachments and `remark.comments` for the comment thread. Render each comment's `attachments` under that comment. Both comment and attachment collections use an empty array when there are no entries.

This example shows the relevant fields from a list response. Each remark also contains the usual student, class, and remark fields.

```json
{
  "status": 200,
  "success": true,
  "message": "Remark list!",
  "data": [
    {
      "remark_id": 2048,
      "remark_type": "Observation",
      "remark_subject": "Class participation",
      "publish": "N",
      "files": [],
      "comments": [
        {
          "comment_id": 81,
          "remark_id": 2048,
          "comment": "Reviewed the student's work after class.",
          "created_by": "teacher_104",
          "created_at": "2026-12-08T09:15:00.000000Z",
          "attachments": [
            {
              "attachment_id": "80e70be7-74f9-4e42-9c06-a39806c161b4",
              "file_name": "review-notes.pdf",
              "file_size": 184320,
              "created_by": "teacher_104",
              "created_at": "2026-12-08T09:15:00.000000Z",
              "file_url": "https://school-api.example/api/student-remarks/2048/comments/81/attachments/80e70be7-74f9-4e42-9c06-a39806c161b4"
            }
          ]
        }
      ]
    }
  ]
}
```

| Field | Frontend use |
| --- | --- |
| `comment_id` | Integer ID for the comment and its UI key. Comments arrive in ascending ID order. |
| `remark_id` | Parent remark ID. Use the ID of the exact remark row being edited. |
| `comment` | Render as plain text. Preserve line breaks where useful. |
| `created_by` | String user account ID. Resolve it through the app's existing user data if you need a display name. |
| `created_at` | ISO 8601 timestamp. Format it using the app's date and time settings. |
| `attachments[]` | Files linked to this comment. Each file has its own author and timestamp. |
| `attachment_id` | UUID and UI key for the file. Two files can have the same name. |
| `file_name`, `file_size` | Original upload filename and size in bytes. |
| `file_url` | Authenticated download endpoint. Fetch the URL with the current bearer token. |

## Post comments

For a new remark, include `comments` in the existing `POST /api/save_remarkobservationforstudents` request. The backend creates the remark and its comments together. If the request selects several students, each student's new remark receives the same comments and files. The save response keeps the existing `200` shape with `status`, `message`, and `success`. Refresh the remark list to display the saved rows and comment IDs.

For an existing remark, send one or more entries in `comments` to `POST /api/student-remarks/{remark_id}/comments`. Both endpoints accept the same comment fields. Use JSON when the request has no files, or multipart form data when uploading files.

| Multipart field | Value |
| --- | --- |
| `comments[0][comment]` | Required non-blank text, up to 5,000 characters. |
| `comments[0][attachments][]` | Optional file part. Repeat the field for each attachment. The API limit is 10 MB per file (10,240 KiB). |
| `comments[1][comment]` | Text for a second comment in the same request. |
| `comments[1][attachments][]` | Optional files for the second comment. |

Each comment requires text, including comments with files. Omit the attachment field when there are no uploads. Send only `comment` and optional `attachments` inside each entry. The server assigns IDs, timestamps, and `created_by` from the authenticated account.

Text-only JSON body

```json
{
  "comments": [
    { "comment": "Reviewed the student's work after class." },
    { "comment": "Follow up next week." }
  ]
}
```

Browser upload example. Use an absolute `apiBase` ending in `/api`, with any deployment subdirectory already included. The `drafts` argument is an array of objects with `comment` text and optional `attachments` containing browser `File` objects.

```js
function appendRemarkComments(body, drafts) {
  for (const [index, draft] of drafts.entries()) {
    body.append(`comments[${index}][comment]`, draft.comment);

    for (const file of draft.attachments ?? []) {
      body.append(`comments[${index}][attachments][]`, file);
    }
  }
}

// remarkFormData contains the existing remark fields and any userfile[] uploads.
async function saveStudentRemark(apiBase, token, remarkFormData, drafts = []) {
  appendRemarkComments(remarkFormData, drafts);
  return postRemarkForm(`${apiBase}/save_remarkobservationforstudents`, token, remarkFormData);
}

async function postRemarkComments(apiBase, token, remarkId, drafts) {
  const body = new FormData();
  appendRemarkComments(body, drafts);
  const result = await postRemarkForm(`${apiBase}/student-remarks/${remarkId}/comments`, token, body);
  return result.data;
}

async function postRemarkForm(url, token, body) {
  const response = await fetch(url, {
    method: "POST",
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: "application/json",
    },
    body,
  });
  const result = await response.json().catch(() => null);

  if (!response.ok) {
    const error = new Error(result?.message || "Could not save comments.");
    error.status = response.status;
    error.fields = result?.errors ?? {};
    throw error;
  }

  return result;
}
```

Let the browser set the multipart `Content-Type` and boundary. If your API client applies a default JSON `Content-Type`, omit it for this request.

Posting to an existing remark returns `{"status":201,"success":true,"data":[...]}`. The `data` array contains the newly created comment objects in the same shape as `remark.comments[]`. Append them to the matching remark by `comment_id`, or refresh the list. Clear the draft after success and disable the submit control while the request is in progress. If the connection drops after submission, refresh the remark list before retrying to avoid a duplicate remark or comment.

## Download an attachment

Use an authenticated request to the returned `file_url`, then save the response as a blob using `file_name`. This lets the browser send the bearer token.

```js
async function downloadRemarkAttachment(apiBase, token, attachment) {
  const url = new URL(attachment.file_url);
  if (url.origin !== new URL(apiBase).origin) {
    throw new Error("The attachment URL is outside the configured API origin.");
  }

  const response = await fetch(url, {
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: "application/json",
    },
  });

  if (!response.ok) {
    const error = new Error("Could not download the attachment.");
    error.status = response.status;
    throw error;
  }

  const objectUrl = URL.createObjectURL(await response.blob());
  const link = document.createElement("a");
  link.href = objectUrl;
  link.download = attachment.file_name;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
}
```

## Errors and remark lifecycle

| Status | Frontend behavior |
| --- | --- |
| `401` | Use the app's usual reauthentication flow for an expired or invalid session. |
| `403` | Comment posting is disabled in an impersonated session. Keep the draft if the UI allows it. |
| `404` | The remark or file is unavailable to this token. Refresh and check the selected academic year, ownership, or whether the remark was deleted. |
| `422` | Show the validation message beside the relevant draft or file. Laravel uses keys such as `comments.0.comment` and `comments.0.attachments.1`. Keep the user's input. |
| `413` | The server or proxy can reject an oversized request before Laravel validates individual files. Reduce the upload size and try again. |
| `5xx` | Keep the draft and show a retryable error. Refresh the thread if the request outcome is unclear. |

Comments can be added to a saved draft or a published remark. Use the existing remark update endpoint for editing the remark and the new comment POST for adding comments. The available comment actions are create, display, and download. Deleting a draft removes its comments and comment files. Deleting a published remark hides it and blocks future comment posts and attachment downloads.

## Acceptance checks

- Save a draft with two comments and a file in one request. Refresh the list and verify that it contains the remark, both comments, and the file. Also save a remark without comments and confirm that it displays an empty comments section.
- Submit a text-only comment, then submit two comments together with two files on the first comment and zero on the second. Refresh and verify each file appears under the correct comment.
- Download two files that share a filename and verify their contents match the selected attachments. Confirm the remark's own `files` list still displays its attachments.
- Try a blank comment and a file over the allowed size. Confirm that the form retains input and shows the correct validation error.
- Try the attachment URL using a different staff account or academic year. Verify that access is denied. Verify that a deleted remark's download also returns `404`.

The `remark_comment_detail` migration has been applied to the Arnolds SACS test database. Run the frontend against an API deployment that includes these routes and controller changes.
