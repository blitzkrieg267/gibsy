# KRECK AI client API (SMS / Gibbon)

An AI client that runs elsewhere (for example Ollama on a laptop) can answer questions about a person's SMS data
**without database access, SMS secrets or raw queries**. It holds only that person's own token. The SMS decides what
that person may see; the client can never widen it. Same idea as the LMS side (`local_kreck`, `docs/AI_CLIENT.md`).

## Who is served

Roles come from Gibbon itself, never from the caller:

| Role | How it is decided | Tools |
|---|---|---|
| student | role category Student | `my_profile`, `my_classes`, `my_attendance`, `my_timetable`, `my_lessons`, `my_homework`, `search_lessons`, `my_marks`, `school_calendar`, `my_invoices` (only if the school allows it) |
| parent | role category Parent, plus a family link with *child data access* = Y | `my_children`, and the student tools for one linked child (`child` argument) |
| admin | Staff role that Gibbon allows to use **Kreck Settings** | `school_overview`, `find_student`, `student_summary`, `student_marks`, `students_needing_attention`, `search_lessons`, `school_calendar` |
| teacher / other staff | recognised, not served in this release | none |

A parent with several children is asked which one ("choose_child"). A student's `child` argument is ignored.
Arguments are checked against each tool's schema, results are capped at 20 KB, and every call is logged (who, which
tool, success: never the arguments or the data) and limited per hour.

Lessons, homework, marks and search only return what the teacher published to that audience (`viewableStudents` /
`viewableParents` on lessons and markbook columns, finished columns only). Teacher notes are never returned. An
administrator names a student in words ("Amara Mokoena"); if two match, the tool returns a short pick-list.

The in-site chat (`docs/AI_ASSISTANT.md`) uses these same lookups, with its own on/off switch and its own limit.

## Turn it on (administrator, command line)

```bash
php "modules/Kreck Bridge/cli/kreck_api_token.php" enable          # off by default
php "modules/Kreck Bridge/cli/kreck_api_token.php" create <username> 30 "laptop test"   # token shown once
php "modules/Kreck Bridge/cli/kreck_api_token.php" list
php "modules/Kreck Bridge/cli/kreck_api_token.php" revoke <username>
```

Only the token's hash is stored. Settings (in `gibbonSetting`, scope Kreck Bridge): `assistantApiEnabled` (N),
`assistantApiLimit` (300 per hour), `assistantStudentsSeeFees` (N).

## Calls

```bash
curl -s -X POST "$SMS/modules/Kreck%20Bridge/kreck_api.php" -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"op":"tools"}'
curl -s -X POST "$SMS/modules/Kreck%20Bridge/kreck_api.php" -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' -d '{"op":"run","name":"my_attendance","args":{"days":30}}'
```

Error codes: `disabled`, `nocapability`, `role`, `unknowntool`, `badargs`, `throttled`, `toolarge`, `not_permitted`,
`unavailable`, `no_children`, `choose_child`, `unknown_child`. A missing or bad token returns HTTP 401.

## What leaves the SMS

Everything a tool returns goes to whichever model the client uses. Use fake data when the model host is a laptop or a
tunnel, and name the model host as a processor in your privacy notice before using real data.
