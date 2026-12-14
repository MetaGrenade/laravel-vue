# Support attachments

A ticket can carry a file. A picture is drawn again before it is stored. Anything else on the allow-list is kept as it arrived, on a private disk, and is downloaded only by someone who may see the ticket.

> **Status:** built: pictures are decoded and saved again as WebP. **Not built:** see [below](#not-built).

## Using it

On a new ticket or a reply, choose up to five files, each at most 10 MB. A JPEG, PNG, GIF or WebP is decoded and saved again as WebP, at its own size, so the file that is stored is not the file that was uploaded. A note in the picture (a camera location, a comment) does not survive. A picture with more pixels than the shop allows is refused before it is decoded, and the ticket or reply is not saved. A PDF, a plain text or CSV file, JSON, a zip or a spreadsheet is kept as it arrived. Anything else is refused.

What is refused is said in words, on the page and in the API alike: a file that is too large, of a kind that cannot be attached, or that did not upload, and too many files, are each refused with a sentence that says which file (its place among the ones chosen: "File 2") and what is wrong with it (`forms.attachments.*`, made in `App\Support\AttachmentMessages`). "File 2 is larger than 10 MB. Choose a smaller file." and "File 1 is not a kind of file that can be attached here. Use a picture, a PDF, a text, CSV or JSON file, a spreadsheet or a zip." take the place of Laravel's "The attachments.1 field must not be greater than 10240 kilobytes" and a list of twelve media types. A ticket, a reply from the member and a reply from an agent share one set of rules, `SupportAttachmentStorage::rules()`.

The stored name is generated. The download uses the name the person chose, with `.webp` for a picture, and is always sent as a download. A type that is not on the list of types the browser may render is sent as an opaque file. A disk the web server would serve is refused, so a wrong `SUPPORT_ATTACHMENT_DISK` cannot publish the files. See [private-uploads.md](private-uploads.md).

## Not built

- **Pictures already on a ticket.** They are not drawn again on their own.
- **A virus scan.** A file that is not a picture is kept as it arrived, on a private disk, and only somebody who may see the ticket can download it, always as a download. An earlier attempt added a scanner contract with a default that scanned nothing, and a place for blocked files; nothing was ever scanned. A scan that works needs choices that are the site owner's: which scanner (ClamAV, over its socket, is the usual one), whether an upload is refused or let through when the scanner cannot be reached, whether it runs before the reply is saved (the member waits) or after (the file is on the ticket for a while), and where a blocked file goes. It is on the roadmap's list of [later candidates](ROADMAP-v1.0.0.md#12-out-of-scope-for-10-candidates-for-1x).

## Testing

`tests/Feature/Support/AttachmentRefusalWordsTest.php`: the words for each refusal on a new ticket and on a reply, and in the API; `tests/Feature/Admin/SupportTicketThreadTest.php` has the same for an agent's reply.

`tests/Feature/Support/SupportAttachmentImageTest.php`: a picture is stored as WebP and a note in the file does not survive; a picture with too many pixels opens no ticket and adds no reply; a PDF is kept as the uploaded file. Downloads, the move off the public disk, and the refusal of a public disk are covered by `tests/Feature/Support/SupportAttachmentDownloadTest.php`.
