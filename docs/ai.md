# AI and AI assistants

Quick Forms works with AI in three separate ways:

- [tools for AI assistants](#tools-for-ai-assistants-mcp) that support MCP, through Craft's MCP server;
- [WebMCP](#agents-in-visitors-browsers-webmcp), for agents in visitors' browsers;
- [AI features](#ai-features) in the control panel and in spam screening.

Each is turned on separately. None is needed to use forms.

## Tools for AI assistants (MCP)

An AI assistant that supports MCP can connect to Craft's own MCP server and use Quick Forms' tools. On Craft 5 you
need Craft 5.12 or later. Craft's documentation explains how to connect an assistant.

Each tool runs as the user the assistant acts for. It checks that user's permissions, and only tools for what the
user may do are offered.

| Tool | What it does | Changes something | Permission |
|---|---|---|---|
| `quick_forms_forms_list` | Lists the forms | No | View forms |
| `quick_forms_form_read` | Reads a form as its JSON document | No | View forms |
| `quick_forms_field_types` | Lists field types and their settings | No | View forms |
| `quick_forms_attention` | Lists what needs attention, such as failing emails or integrations | No | View forms |
| `quick_forms_submissions_list` | Lists a form's submissions, newest first | No | View submissions |
| `quick_forms_figures` | The last seven days against the seven before | No | View submissions |
| `quick_forms_results` | Counts of answers to choice, rating and scale fields, and quiz scores | No | View submissions |
| `quick_forms_form_create` | Makes a form from a JSON document | Yes | Create forms |
| `quick_forms_form_update` | Saves a changed form as its next version | Yes | Edit forms |

`quick_forms_form_read` leaves out notifications and integrations for people who may not edit forms.

### Settings an admin turns on

Both are off by default, under **AI assistants** in the Quick Forms settings, and only admins can change them.

- **Let assistants make and change forms** offers `quick_forms_form_create` and `quick_forms_form_update`.
- **Let assistants read answers** adds answers to `quick_forms_submissions_list`. Without it, assistants see each
  submission's ID, date, status, site and whether a browser agent filled it in. Answers of encrypted fields are never
  given.

Answers can hold personal data, which then goes to the assistant's AI provider. See [privacy.md](privacy.md).

### When an assistant changes forms

- A new form starts off. A person turns it on.
- Every save is a new version in the form's history, marked as an assistant's, so you can restore an earlier one.
- An update is refused if someone saved the form after the assistant read it.
- The builder's limits apply. Without "Change advanced form settings", the user can't change things such as handles,
  payments, spam protection or who gets emails. Only admins can add integrations that create entries or users.

## Agents in visitors' browsers (WebMCP)

A form can mark itself as a tool that an AI agent in a visitor's browser may fill in for them, in browsers that
support WebMCP.

Turn on **Let AI agents in the browser fill it in** in the form's settings, under **Data and privacy**. Write one or
two sentences in **What the form is for, for agents**. Without them, agents get the form's description, or its name.

The form then carries its handle as the tool name, the description, and each field's instructions. Write clear
instructions, because agents read them. The visitor still sends the form: it's never sent automatically.
Submissions say when the browser reported an agent. Spam checks apply as usual (see [spam.md](spam.md)).

This doesn't use an AI provider, and it works without the AI features below.

## AI features

| Feature | Where | What it does | Permissions |
|---|---|---|---|
| Draft a form | New form, "Or describe the form, and AI drafts it" | Drafts a form from a description, a PDF or a screenshot | Use AI, Create forms |
| Change a form | **Ask AI** in the builder | Makes the changes you ask for. **Apply** them, then Undo takes them back | Use AI, Edit forms |
| Fill in a translation | **Fill the empty boxes** on a form's Translations screen | Translates the texts that have no translation yet | Use AI, Edit forms |
| Sum up answers | **Summarize with AI** on a form's Results screen | A summary and main points of a text or paragraph field | Use AI, View submissions |
| Screen for spam and sort | A form's **AI** settings | Flags spam and puts a category in a hidden field | No user involved |

Nothing is saved until a person accepts it. A drafted form starts off, a change is shown in the builder before you
apply it, and translations wait for you to save them. A summary is only shown to you. Check what AI writes before you
use it.

### Turning it on

AI is off until an admin turns on **Turn AI on** in the Quick Forms settings. While it's off, nothing goes to an AI
provider. Then give people the **Use AI** permission, along with the other permissions each feature needs.

### Providers on Craft 6

Craft 6's own AI settings choose the provider and model. Quick Forms adds three tasks there:

| Task | Handle |
|---|---|
| Build and translate forms | `quick-forms:build` |
| Screen form submissions | `quick-forms:screen` |
| Summarize form answers | `quick-forms:summarize` |

Whether a PDF or a screenshot can be attached depends on what the chosen model reads.

### Providers on Craft 5

Craft 5 has no AI settings, so you use your own key. In the Quick Forms settings, choose:

- **AI provider**: OpenAI, Google Gemini, Mistral, or another service with an OpenAI-compatible API;
- **Address of the API**: only for another service. It must be an `https://` address on the public internet;
- **API key**: the environment variable that holds the key, `$QUICK_FORMS_AI_KEY` by default;
- **Model**: the model's name, as the provider calls it. It must be able to answer in JSON to a schema.

```bash
# .env
QUICK_FORMS_AI_KEY="your-key"
```

Screenshots (PNG, JPEG or WebP) work when the model reads images. PDFs work with OpenAI and Gemini. A file can be
10 MB at most. OpenAI and Gemini are asked not to store the request.

Only admins can change AI settings.

### Limits

| Setting | Default |
|---|---|
| **Questions per user per day** | 50 |
| **Questions per site per month** | 2,000 |
| **Answers a summary needs** | 10 (3 at least) |

The monthly limit counts everyone's questions together, including the screening of posts. Once a site reaches it,
posts go through without screening until the month ends. Calls that fail because of the setup, the key, the model,
the account's credit or a busy provider don't count. The settings screen shows this month's questions and tokens.

Your provider bills you for what you use.

### What's sent

| Feature | What goes to the provider |
|---|---|
| Draft a form | Your description, and the file you attach |
| Change a form | The form's pages and fields, and your request |
| Fill in a translation | The form's texts |
| Sum up answers | The field's label and up to 300 of its newest answers |
| Screen for spam and sort | The site's name, the form's name, your categories, and the answers of the listed fields |

Don't put personal data in a description, and check a PDF or screenshot for it before you attach it.

**Answers are sent only from fields on the form's list for AI.** Choose them under **Fields AI may read** in the
form's **AI** settings. Encrypted fields, files, signatures and payments never go, whatever the list says. Fields
with fields inside them (groups, repeaters and tables) don't go either. With an empty list, there's nothing to
screen or sum up.

The names, emails and other details people typed in a listed field do go, so list only what's needed. See
[privacy.md](privacy.md).

### Screening posts

In the form's settings, under **AI** (which takes "Change advanced form settings"):

- **Screen posts for spam** puts a post AI takes for spam in the spam folder.
- **Field for the category** and **Categories** (20 at most, separated by commas) make AI put a category in a hidden
  field. Use it in conditions for [notifications](notifications.md) or [integrations](integrations.md), for example
  to send Billing posts to a different address.

Screening runs after the other spam checks pass. It waits up to 15 seconds. If AI can't answer, the post goes
through and the category stays empty. See [spam.md](spam.md).
