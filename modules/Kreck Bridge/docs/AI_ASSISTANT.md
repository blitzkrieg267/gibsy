# KRECK AI Assistant inside the SMS (Gibbon)

A chat for students, parents and administrators that answers from this site's own data in plain words, using a language
model you run (Ollama) or rent (any OpenAI-compatible service). It is the SMS counterpart of the chat in the KRECK LMS and
uses the same pipeline and the same lookups as the token API (`docs/AI_CLIENT.md`).

## What people can ask

| Who | Examples |
|---|---|
| Student | "What homework do I have?", "What is on my timetable tomorrow?", "What are my marks?", "Explain photosynthesis" (answered from the lessons they can see), "When is the next school closure?", "How is my attendance?" |
| Parent | The same, about one linked child (the assistant asks which child when there are several). Fees too. |
| Administrator | "School overview", "Who needs attention?" (low attendance or overdue fees), "Summary of Amara Mokoena", "Marks of Amara Mokoena", the school calendar, a lesson search |
| Teachers / other staff | Not served yet; they see no menu entry and no button. |

Lessons, homework and marks only appear when the teacher published them to that audience (the *viewable to students /
parents* flags; finished markbook columns only). **Teacher notes are never used.** A student can never reach another
student's data, and a parent only their linked children (with *child data access*). The model never sees the database
and never picks a person: it only chooses among the lookups that this person's role may use, PHP runs them as the
logged-in person, and the answer is written only from what they returned.

## Turn it on (about two minutes, administrator)

1. **Kreck Settings → AI Assistant.** Choose the provider, enter the model address and name (for Ollama
   `https://your-host:11434` and for example `llama3.1:8b` or `qwen2.5:7b-instruct`; use an instruct model, not a
   coder model). Add the basic-auth user/password or the API key if your server needs one.
2. Press **Test connection**. It uses what is typed in the form (a blank password/key means the saved one) and tells you in
   plain words what is wrong if it fails.
3. Switch **Enable AI Assistant** on and save. That is the single on/off switch for this site.
4. Keep **Button on every page** on if you want the "Ask KRECK" button everywhere. Saving applies a one-block page patch
   to `index.php` (see below). Turn it off to keep only the menu entry **Bridge → AI Assistant**.

Turning the switch off at any time stops the page, the button and the endpoint immediately (the lookups of the separate
outside-AI token API are controlled by their own switch, *Allow an outside AI client*).

## The page patch (button on every page)

Gibbon has no hook for "something on every page", so the module makes one small, clearly marked edit just before
`index.php` renders the page:

```php
// KRECK-PATCH-BEGIN assistant-button ...
if (is_file($kreckAi = ...'/modules/Kreck Bridge/src/AssistantWidget.php')) {
    try { include_once $kreckAi; $page->addFootExtra(kreck_assistant_widget($guid, $connection2, $session)); } catch (\Throwable $e) { }
}
// KRECK-PATCH-END assistant-button
```

It cannot break a page (try/catch, and the file is optional), shows nothing unless the assistant is enabled and the person
is served, is backed up (`index.php.kreck-orig`), is checked to parse before it is written, and is never applied unless you save
Settings with the button on (or press *Apply now* on KRECK Home). A Gibbon upgrade replaces `index.php` and drops the patch:
KRECK Home then shows "not active yet" with an **Apply now** button. **Remove** reverts it byte for byte. Without the patch the
menu page still works.

## Settings (Kreck Settings → AI Assistant)

| Setting | Meaning |
|---|---|
| Enable AI Assistant | The one switch (default off) |
| Button on every page | Needs the page patch (default on once enabled) |
| Provider / address / model | Ollama (`/api/generate`) or OpenAI-compatible (`/chat/completions`) |
| Basic-auth user, password or key | Stored like the LMS token; never shown again; blank keeps the saved value |
| Questions per person per hour | Default 30; 0 = no limit |
| Strict JSON for the planning step | Auto asks Ollama for JSON output (older servers fall back by themselves) |
| Extra guidance | A sentence or two added to every answer (school name, tone) |
| Students may ask about their fees | Parents always can for their children |

## Privacy and safety

* Questions and the model's answers are sent to the model server you configured and nowhere else. Use https when the server
  is not on the same machine, and a model host you trust with student data (or an on-premises one).
* The log keeps only who asked, which lookup ran and whether it worked: never the question, the answer or the data.
* The chat endpoint needs the session, the action permission and a per-session token; the person is always the logged-in
  user, never something the browser sends. The conversation (last six turns) lives in the browser tab only.
* Everything the model or the person writes is shown with `textContent` (no HTML injection); text inside the question,
  history and data cannot close the prompt's blocks.
* A model that returns junk cannot widen anything: unknown or not-allowed lookups are dropped and a keyword router takes over.

## Troubleshooting

| Symptom | Fix |
|---|---|
| "Could not reach the model server" | Check the address and port, that the server is up, and that this website's host can connect to it (firewall/tunnel). |
| "refused the login" | User/password or API key in Settings. |
| "not found" | The model name is not installed there (`ollama list`) or the address has an extra path. |
| "took too long" | Use a smaller model or a GPU; the limit is 120 seconds per model call. |
| Answers are vague | Use an instruct model, not a coder model; check the administrator trace under an answer ("Looked up: …, chosen by: …"). |
| No button | The switch and button setting are on? The page patch is applied (KRECK Home)? The person's role is served and has the AI Assistant permission? |

Administrators see, under each answer, which lookups ran and how they were chosen (never any content).
