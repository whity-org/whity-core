# Trying easy review

A made-up workspace: one form, one route that ends with a certificate signed by
hand, two applications, and three invented people. It takes about five minutes.
It is only for a local or a test copy: a live installation refuses to make it.

## Making it

The document renderer has to run, because the route ends with a printed
certificate.

```
docker compose --profile render up -d
docker exec whity_frankenphp php public/index.php seed --with-review-demo
```

One password for the three people is made up and printed once. To choose it,
set `REVIEW_DEMO_PASSWORD`. On a staging install that is a test copy, add
`--test-copy`. Run it again for two new applications.

| Who | Signs in as |
|---|---|
| Omar Zaki, coordinator | `coordinator@review.example.com` |
| Huda Karim, committee head, also asked for an opinion | `head@review.example.com` |
| Sara Nabil, who applied | `applicant@review.example.com` |

These addresses belong to nobody. On a copy that sends real email, messages to
them come back undelivered.

## Five steps

Keep three private windows open, one for each person. On a local copy,
`omar.localhost`, `huda.localhost` and `sara.localhost` keep the three apart in
one window.

1. **Omar** signs in, opens **Inbox** and an application, reads it, asks Sara
   about one answer (**Ask the applicant**), and asks Huda for an opinion.
2. **Huda** signs in, opens the same application from **Inbox**, writes a
   note on one answer, and sends an opinion.
3. **Omar** opens it again, goes from note to note, decides about each, and
   passes it on for the final decision. **All applications** shows where both are. On the other
   application, Omar sends it back and says what to change.
4. **Huda** approves the first one, prints the certificate, signs it, and tells
   the applicant where to collect it.
5. **Sara** signs in and opens **My submissions**. The question waits there to be
   answered. One says that the certificate
   is ready and where. The other says what to change. Nobody is named, and
   nothing said "approved" before step 4 was finished.

## Sending several to reviewers together

Before step 1, while both applications still wait for Omar:

1. **Omar** opens **Applications** and presses **Choose applications** under
   "Send several to reviewers together".
2. He presses each application to send. A tick means it will be sent. Nothing is
   sent yet.
3. He chooses the reviewers, how long they have, and what they should look at.
4. The last page shows what each reviewer gets and the email word for word.
   **Send** sends it.

**Huda** gets one email for both, one reminder, and one more if the day passes.
An application that can't be sent is named with the reason, and the others still
go. **Take it back** takes all of it back until she answers. Asked about one
application only, she gets the ordinary email.

## خمس خطوات

افتح ثلاث نوافذ خاصة، نافذة لكل شخص.

1. يدخل **عمر** (`coordinator@review.example.com`) إلى **الوارد**، ويفتح أحد الطلبين
   ويقرؤه، ويسأل سارة عن إحدى الإجابات (**اسأل مقدم الطلب**)، ثم يطلب رأي هدى.
2. تدخل **هدى** (`head@review.example.com`)، وتفتح الطلب نفسه من **الوارد**،
   وتكتب ملاحظة على إحدى الإجابات، ثم ترسل رأيها.
3. يفتح **عمر** الطلب مرة أخرى، وينتقل من ملاحظة إلى أخرى ويقرر بشأن كل منها، ثم يحيله
   إلى القرار النهائي. وتعرض **كل الطلبات** مكان الطلبين. أما الطلب الآخر فيعيده
   ويكتب المطلوب تعديله.
4. توافق **هدى** على الطلب الأول، وتطبع الشهادة وتوقّعها، ثم تخبر مقدّمة الطلب بمكان
   استلامها.
5. تدخل **سارة** (`applicant@review.example.com`) إلى **ما أرسلته**. ينتظرها هناك السؤال لتجيب عنه. أحد الطلبين يقول إن الشهادة جاهزة
   ومن أين تُستلم، والآخر يقول ما المطلوب تعديله. لا يظهر اسم أي مراجع، ولم تظهر كلمة
   «موافقة» قبل انتهاء الخطوة الرابعة.

## إرسال عدة طلبات إلى المراجعين معًا

قبل الخطوة الأولى، والطلبان لا يزالان بانتظار عمر:

1. يفتح **عمر** صفحة الطلبات، ويضغط **اختر الطلبات** تحت «أرسل عدة طلبات إلى المراجعين معًا».
2. يضغط على كل طلب يريد إرساله. علامة الصح تعني أنه سيُرسل. لم يُرسل شيء بعد.
3. يختار المراجعين، ومدة الرد، وما ينظرون فيه.
4. تعرض الصفحة الأخيرة ما يصل إلى كل مراجع ونص الرسالة كما هو. ويرسلها زر **أرسل**.

تصل إلى **هدى** رسالة واحدة عن الطلبين، وتذكير واحد، وآخر إذا مضى اليوم. الطلب الذي لا يمكن
إرساله يُذكر مع السبب، ويُرسل الباقي. ويسحب زر **اسحب الطلب** ذلك كله ما لم يصل رد. وإذا سُئلت
عن طلب واحد، تصلها الرسالة المعتادة.
