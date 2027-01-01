# Adding files

A clickable card for one upload control used everywhere (WHIT-2078). **Status: approved 1 January 2027 and built for the form pages: public forms, forms for members, the guided way, and a submission that came back.** The code is `web/components/files/` and `web/lib/files/`. It extends the `FileUpload` card (dashed area, progress, done, error with Try again) and changes no decided value.

Open `index.html`. The row above the screen changes the screen, language, look and size; it is not part of the design. Choose, drop or paste your own files to try it: nothing leaves the page, the sending is only played. The address opens one state: `index.html#view=problems&lang=ar&theme=dark&device=phone`, with `bare=1` to hide the row. `pictures/` holds the states. The Arabic is working copy for a native speaker's review.

## How it behaves

- **Before:** the kinds, the largest size and how many files, always visible. After the first file: how many more fit.
- **Choosing:** drag, paste, or the button. On a phone: Take a photo, Choose photos, Choose files. An iPhone browser shows its own menu with the same three choices, so ours is skipped there.
- **Checked before sending:** kind, size, empty, damaged, password, same file. The server checks again and decides.
- **Sending:** two at a time, each with its own bar and Cancel. The person can go on filling in the form. Send waits for the files.
- **Connection lost:** finished files stay, the rest carry on by themselves. A failed file has Try again.
- **Attached:** picture or icon, name, kind, size, Open, Remove; Replace where there is one file or the file was sent before. Remove happens at once, with Undo.
- **Sent earlier:** shown as kept. Sending again without touching them keeps them, as today.
- **Password:** a warning, not a refusal: the file stays attached.
- **Same file:** not added twice to one question. Under another question it is attached, and the person is asked whether they meant it.
- **Too many:** the ones that fit are added, the others are named.
- **Keyboard and screen reader:** every action is a button named with its file; bars are progress bars; adding, finishing, removing and failing are announced; sending with a required question empty moves to its button.

Choosing files for several questions together, and using a file already attached to another question, both stay and use the same rows.

## Where the built one differs

- **Not built:** the last two states, Only reading and Other places. Pages that only show files keep their own Open and Download, and the other places that take files move over later.
- **Added:** a note for when the upload limit is met. It says when the files go on by themselves.
- **A Word file with a password is refused**, because the server can't accept it. A PDF with a password is attached with a warning, as drawn.
- **No Open after coming back** to an answer that was saved but not sent: the file's name, size and Replace are there.
- The button for a file used in another question names the file, and the sentence for an empty question says "here, then try again".
