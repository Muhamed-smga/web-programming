# AI Log

## Milestone 1

### Tools and tasks
- Tool: Copilot agent mode; Backend agent (model not specified).
- Task: Add a footer.
- Main prompt: “not sure.”
- Generated: Footer changes and an unwanted navbar change.
- Kept, changed, or rejected: Rejected all generated changes.

### Where the AI was wrong
- What was wrong: The Backend agent made frontend changes despite being instructed not to do frontend work.
- How it was noticed: Testing showed it had done work it was told not to do.
- How it was fixed: Rejected/reverted the generated changes.

## Milestone 3

### Tools and Tasks

- **Backend and Frontend Agents:** Used to implement business logic, CRUD routes, API documentation, and weather API integration.
- **My Involvement:** I reviewed the generated code and made changes where necessary.

### Where the AI Made Mistakes

- No significant mistakes were noticed.

## Milestone 4

### Tools and Tasks

- **Copilot Backend Agent:** Used for authentication, role middleware, logging, error handling, and backend API support.

- **Copilot Frontend Agent:** Used for the API client, login and registration, displaying real data, admin CRUD panel, dashboard, and weather integration.

- **Reviewer Agent:** Used to review the backend and frontend, identify problems, and check whether the requirements were met without modifying any files.

- **My Involvement:** I personally reviewed all AI-generated code, made changes where necessary, and completed the parts I could independently.

### Where the AI Made Mistakes

- **Backend:** Issues included unprepared SQL queries, incorrect error-handling implementation, missing request logs, a race condition when deleting administrators, and missing JWT tests.

- **Frontend:** Issues included incorrect validation limits, calls to nonexistent favorites endpoints, and outdated admin role information.

- **How I Fixed Them:** After the reviewer identified these issues, I sent separate prompts to the backend and frontend agents to address them. I also adjusted my prompts and fixed the parts I could independently.