---
title: View Finalized Shipments
summary: Open the reports of finalized shipments, email them to participants and replace a summary report
tags: [reports, finalize, email, downloads]
---

# View Finalized Shipments

**Analyze → View Finalized Shipments** lists every PT survey that
has at least one finalized shipment. Use it after you finalize:

- to open the final reports of a shipment
- to email the reports to participants
- to replace a summary report PDF

Participants can already download their reports from their
dashboard. This page does not change the reports.

## Find a PT survey

The table shows one row per PT survey.

| Column | What it shows |
|---|---|
| PT Survey Date | The date of the survey |
| PT Survey Code | The survey code |
| Shipment Code(s) | The finalized shipments in the survey |
| Status | The status of the survey |
| Action | **View Shipments**, which opens the survey's shipments |

- Choose a scheme in **All Scheme Types** to list only the surveys
  with a finalized shipment of that scheme.
- Type in **Search Survey Code** or **Search Code** to filter by
  survey code or shipment code.

## Open the shipments of a survey

1. Click **View Shipments** in the Action column.
2. The survey's shipments open under the row, and the button
   changes to **Hide Shipments**.
3. Each shipment row has its own buttons:
   - **Final Reports** opens the shipment's final reports.
   - **Send Reports via Email** emails the shipment's reports to
     its participants.
   - **Replace Summary Report** replaces the shipment's summary
     report PDF.

A survey can hold several shipments. Each button acts only on the
shipment in its row.

When you come back to this page, ePT opens the survey you opened
last time. The first time, it opens the newest survey. If every
panel is closed, the first **View Shipments** button pulses so you
can find it.

## The final reports of a shipment

**Final Reports** opens the page *You are currently viewing
reports for* followed by the shipment code. The **Final Reports**
button on the Evaluate, Generate Reports and Finalize pages opens
the same page.

| Item | What it does |
|---|---|
| **Download Summary Report** | Downloads the summary report PDF |
| **Download All Reports** | Downloads a ZIP file with every participant's report |
| **Participant reports downloaded** | Shows how many participants downloaded their report, and how many have not yet |
| **Summary reports downloaded** | Shows how many participants downloaded the summary report |
| **Copy Emails : Passed** | Copies the email addresses of the participants who passed, and of their data managers |
| **Copy Emails : Unsatisfactory** | Copies the email addresses of the participants with unsatisfactory performance, and of their data managers |
| **Copy Emails : PTCC** | Copies the email addresses of the active PTCCs mapped to the enrolled participants. TB instances only |

The participant table lists each participant's result, response
status and report. Use **Expand Filters** to narrow it.

## Email the reports to participants

1. Open the survey's shipments.
2. Click **Send Reports via Email** on the shipment's row.
3. Confirm. The question names the shipment.

ePT queues one email for each participant of the shipment, with
the links to the participant's report and the summary report. The
button turns grey when the emails are queued. If the same emails
are still waiting in the queue, ePT does not queue them twice.

Excluded participants, and participants without a report, get no
email. **Configure → Job Tracking** shows the email job.
**Configure → Failed Emails** shows emails that could not be sent.

## Replace a summary report

1. Open the survey's shipments.
2. Click **Replace Summary Report** on the shipment's row.
3. Choose the new PDF.
4. Check the file, then click **Confirm Summary Report
   Replacement**.

Only admins with the privilege to replace finalized summary reports
see this button. ePT refuses the replacement for anyone else, and
for a shipment that is not finalized. The participant reports do not change.

## Tips

- **Email the reports only once.** Each click after the emails are
  sent emails every participant again.
- **To fix a mistake in the reports, do not finalize again.** A
  finalized shipment is locked. Replace the summary report here,
  or change the comment with **Update Comment** on the finalize
  page.
