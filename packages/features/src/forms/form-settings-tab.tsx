"use client"

import type { ReactNode } from "react"

import { BilingualField } from "./bilingual-field"
import { FORM_TEXT_MAX } from "./long-texts"
import { Button } from "@whity/ui/button"
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@whity/ui/card"
import { IconButton } from "@whity/ui/icon-button"
import { Input } from "@whity/ui/input"
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@whity/ui/select"
import { Switch } from "@whity/ui/switch"

import { monthNames, useDateLocale } from "../datetime"
import { useTranslation } from "../i18n"
import { useFormLanguages } from "./form-languages"
import { BannerPicker } from "./banner-picker"
import { useCurrentLanguage } from "./language"
import { FormShortLink } from "./form-short-link"
import type { FinalTemplateOption, FormBannerValue, FormRow, FormSectionDef, GuidedFillMode, LocalizedMap } from "./types"
import { localizedText } from "@whity/ui/localized-text"

/** Shares to choose from; one set another way is listed too. */
const GUIDED_SHARES = [10, 25, 50, 75, 90]

/** The parts of a form the Settings tab edits, held together so one save bar covers them. */
export interface FormSettings {
  name: LocalizedMap
  /** What the person filling it in reads as its heading; empty shows the name. */
  title: LocalizedMap
  banner: FormBannerValue | null
  description: LocalizedMap
  submit_label: LocalizedMap
  reference_format: string
  /** WHIT-1017: when the reference is given. */
  reference_assign: "submit" | "approval"
  sections: FormSectionDef[]
  /** WHIT-1713: the workspace's own words in the approval email. */
  approved_email: LocalizedMap
  /** WHIT-1970: as typed; empty says nothing. */
  usual_answer_days: string
}

export function FormSettingsTab({
  form,
  settings,
  readOnly,
  publicBusy,
  onChange,
  onPublicLink,
  onCopyLink,
  onShortLink,
  onMemberAccess,
  onSignInRequired,
  onGuided,
  onUploadBanner,
  finalTemplates,
  onFinalDocument,
  onSentBackEmail,
  documentFit,
  unfinished,
}: {
  form: FormRow
  settings: FormSettings
  readOnly: boolean
  publicBusy: boolean
  onChange: (next: FormSettings) => void
  onPublicLink: (enabled: boolean) => void
  onCopyLink: () => void
  /** WHIT-1618: resolves to why the short address was refused, or null when it was kept. */
  onShortLink?: (change: { alias: string | null } | { generate: true }) => Promise<string | null>
  onMemberAccess: (open: boolean) => void
  /** WHIT-920: ask visitors to sign in before they send the form. */
  onSignInRequired?: (required: boolean) => void
  /** WHIT-1707: the guided way on this form, kept at once like the link. */
  onGuided?: (changes: { guided_fill?: GuidedFillMode | null; guided_share?: number }) => void
  /** Uploads a picture as the banner; resolves true when the server kept it. */
  onUploadBanner?: (file: File) => Promise<boolean>
  /** WHIT-921: published templates the final document can be made with. */
  finalTemplates?: FinalTemplateOption[]
  /** WHIT-921: change the final document template, or whether the applicant gets the final document. */
  onFinalDocument?: (changes: { final_template_id?: number | null; final_document_to_applicant?: boolean }) => void
  /** How the chosen template and the form fit, and making a template from the form. */
  documentFit?: ReactNode
  /** WHIT-1762: reminders to people who started the form and did not send it. */
  unfinished?: ReactNode
  /** WHIT-1713: whether a send-back is emailed to the person who sent it. */
  onSentBackEmail?: (on: boolean) => void
}) {
  const t = useTranslation("forms")
  const september = monthNames(useDateLocale())[8] ?? ""
  const { enabled, setEnabled } = useFormLanguages()
  const { currentLanguage } = useCurrentLanguage()
  const shownTitle =
    localizedText(settings.title, currentLanguage) || localizedText(settings.name, currentLanguage) || t("builder.untitled", "Untitled form")

  function setSection(index: number, patch: Partial<FormSectionDef>) {
    onChange({ ...settings, sections: settings.sections.map((s, i) => (i === index ? { ...s, ...patch } : s)) })
  }

  function addSection() {
    const taken = new Set(settings.sections.map((s) => s.key))
    let n = settings.sections.length + 1
    while (taken.has(`section_${n}`)) n += 1
    onChange({ ...settings, sections: [...settings.sections, { key: `section_${n}`, title: {}, description: {} }] })
  }

  return (
    <div className="max-w-3xl space-y-6">
      <Card>
        <CardHeader>
          <CardTitle>{t("builder.settings.languages", "Languages")}</CardTitle>
          <CardDescription>
            {t(
              "builder.settings.languages.body",
              "Choose the languages you write this form in. Switching one off hides its fields here and stops asking for it. Text already written stays on the form, and this choice is kept in this browser only."
            )}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {(["en", "ar"] as const).map((language) => (
            <div key={language} className="flex items-center gap-3">
              <Switch
                id={`form-language-${language}`}
                checked={enabled.includes(language)}
                disabled={readOnly || (enabled.length === 1 && enabled.includes(language))}
                onCheckedChange={(on) => setEnabled(language, on)}
              />
              <label htmlFor={`form-language-${language}`} className="text-sm font-medium">
                {language === "en" ? t("builder.lang.en", "English") : t("builder.lang.ar", "Arabic")}
              </label>
            </div>
          ))}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t("builder.settings.shown", "What people filling it in see")}</CardTitle>
          <CardDescription>
            {t("builder.settings.shown.body", "The top of the form, on the signed-in page and on its public link.")}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-5">
          <BannerPicker
            value={settings.banner}
            title={shownTitle}
            description={localizedText(settings.description, currentLanguage)}
            readOnly={readOnly}
            onChange={(banner) => onChange({ ...settings, banner })}
            onUpload={onUploadBanner}
          />
          <BilingualField
            id="form-title"
            label={t("builder.settings.title", "Title")}
            description={t("builder.settings.title.hint", "The heading people read. Leave it empty to show the form name.")}
            value={settings.title}
            onChange={(title) => onChange({ ...settings, title })}
            disabled={readOnly}
            limit={FORM_TEXT_MAX.title}
          />
          <BilingualField
            id="form-description"
            label={t("builder.settings.description", "Description")}
            description={t("builder.settings.description.hint", "Say who receives the form and what happens next.")}
            value={settings.description}
            onChange={(description) => onChange({ ...settings, description })}
            disabled={readOnly}
            limit={FORM_TEXT_MAX.description}
          />
          <BilingualField
            id="form-submit"
            label={t("builder.settings.submit", "Send button text")}
            description={t("builder.settings.submit.hint", "Name what happens, such as “Send application”.")}
            value={settings.submit_label}
            onChange={(submit_label) => onChange({ ...settings, submit_label })}
            disabled={readOnly}
            limit={FORM_TEXT_MAX.submit_label}
          />
        </CardContent>
      </Card>

      {form.guided_fill !== undefined && onGuided !== undefined && (
        <Card>
          <CardHeader>
            <CardTitle>{t("builder.settings.guided", "Guided way (beta)")}</CardTitle>
            <CardDescription>
              {t("builder.settings.guided.body", "One question at a time, with big buttons. People can switch between it and the normal form without losing anything.")}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-1.5">
              <label htmlFor="form-guided" className="text-sm font-medium">
                {t("builder.settings.guided.mode", "On this form")}
              </label>
              <Select
                value={form.guided_fill ?? "workspace"}
                disabled={readOnly || publicBusy}
                onValueChange={(value) => onGuided({ guided_fill: value === "workspace" ? null : (value as GuidedFillMode) })}
              >
                <SelectTrigger id="form-guided">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="workspace">{t("builder.settings.guided.workspace", "Same as the workspace's setting")}</SelectItem>
                  <SelectItem value="off">{t("builder.settings.guided.off", "Off")}</SelectItem>
                  <SelectItem value="offered">{t("builder.settings.guided.offered", "Offered: people start in the normal form and can switch")}</SelectItem>
                  <SelectItem value="test">{t("builder.settings.guided.test", "Test: some people start in the guided way, and both are timed")}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            {form.guided_fill === "test" && (
              <div className="space-y-1.5">
                <label htmlFor="form-guided-share" className="text-sm font-medium">
                  {t("builder.settings.guided.share", "People who start in the guided way")}
                </label>
                <Select
                  value={String(form.guided_share ?? 50)}
                  disabled={readOnly || publicBusy}
                  onValueChange={(value) => onGuided({ guided_share: Number(value) })}
                >
                  <SelectTrigger id="form-guided-share">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {[...new Set([...GUIDED_SHARES, form.guided_share ?? 50])]
                      .sort((a, b) => a - b)
                      .map((share) => (
                        <SelectItem key={share} value={String(share)}>
                          {share}%
                        </SelectItem>
                      ))}
                  </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">
                  {t(
                    "builder.settings.guided.share.hint",
                    "Each person keeps the version they were given, even if you change this. People who already started keep the normal form. The Responses tab shows how the two compare."
                  )}
                </p>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle>{t("builder.settings.about", "About this form")}</CardTitle>
        </CardHeader>
        <CardContent className="space-y-5">
          <BilingualField
            id="form-name"
            label={t("builder.settings.name", "Form name")}
            description={t("builder.settings.name.hint", "What your team calls it in lists and the inbox.")}
            value={settings.name}
            onChange={(name) => onChange({ ...settings, name })}
            disabled={readOnly}
          />
          <div className="space-y-1.5">
            <label htmlFor="form-reference" className="text-sm font-medium">
              {t("builder.settings.reference", "Reference number")}
            </label>
            <Input
              id="form-reference"
              dir="ltr"
              className="font-mono"
              value={settings.reference_format}
              disabled={readOnly}
              placeholder="IRB-{YYYY}-{SEQ:4}"
              onChange={(e) => onChange({ ...settings, reference_format: e.target.value })}
            />
            <p className="text-xs text-muted-foreground">
              {t(
                "builder.settings.reference.hint",
                "Optional. Use {SEQ} once for the running number, and {YYYY}, {YY} or {MM} for the date. Leave empty for no reference."
              )}
            </p>
            <p className="text-xs text-muted-foreground">
              {t(
                "builder.settings.reference.more",
                "Also: {AY:9} for the academic year starting in {month}, {ANSWER:question} for an answer, {ANSWER:question|yes=A|no=B} to turn an answer into text, and {STEP:key} for a value entered during review ({STEP:key:2} writes 2 as 02).",
                { month: september }
              )}
            </p>
          </div>
          <div className="space-y-1.5">
            <label htmlFor="form-reference-assign" className="text-sm font-medium">
              {t("builder.settings.referenceAssign", "When the reference is given")}
            </label>
            <Select
              value={settings.reference_assign}
              disabled={readOnly}
              onValueChange={(value) =>
                onChange({ ...settings, reference_assign: value === "approval" ? "approval" : "submit" })
              }
            >
              <SelectTrigger id="form-reference-assign">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="submit">{t("builder.settings.referenceAssign.submit", "When the form is sent")}</SelectItem>
                <SelectItem value="approval">{t("builder.settings.referenceAssign.approval", "When it is approved")}</SelectItem>
              </SelectContent>
            </Select>
            <p className="text-xs text-muted-foreground">
              {settings.reference_assign === "approval"
                ? t(
                    "builder.settings.referenceAssign.approvalHint",
                    "Given when the review flow finishes approved, before the final document is made. A submission that is not approved gets none."
                  )
                : t("builder.settings.referenceAssign.submitHint", "Given the moment someone sends the form.")}
            </p>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t("builder.settings.sections", "Sections")}</CardTitle>
          <CardDescription>
            {t("builder.settings.sections.body", "A long form shows its sections as steps. Choose a question's section in the Questions tab.")}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {settings.sections.map((section, i) => (
            <div key={section.key} className="flex items-start gap-2 rounded-card border border-border p-3">
              <div className="min-w-0 flex-1 space-y-3">
                <BilingualField
                  id={`section-${i}-title`}
                  label={t("builder.settings.sectionTitle", "Section {number} title", { number: i + 1 })}
                  value={section.title}
                  onChange={(title) => setSection(i, { title })}
                  disabled={readOnly}
                  limit={FORM_TEXT_MAX.title}
                />
                <BilingualField
                  id={`section-${i}-description`}
                  label={t("builder.settings.sectionDescription", "Section {number} description", { number: i + 1 })}
                  value={section.description}
                  onChange={(description) => setSection(i, { description })}
                  disabled={readOnly}
                  limit={FORM_TEXT_MAX.description}
                />
              </div>
              {!readOnly && (
                <IconButton
                  icon="delete"
                  label={t("builder.settings.removeSection", "Remove section")}
                  onClick={() => onChange({ ...settings, sections: settings.sections.filter((_, j) => j !== i) })}
                />
              )}
            </div>
          ))}
          {!readOnly && (
            <Button variant="outline" onClick={addSection}>
              {t("builder.settings.addSection", "Add a section")}
            </Button>
          )}
        </CardContent>
      </Card>

      {form.final_template_id !== undefined && onFinalDocument !== undefined && (
        <Card>
          <CardHeader>
            <CardTitle>{t("builder.settings.final", "Final document")}</CardTitle>
            <CardDescription>
              {t(
                "builder.settings.final.body",
                "When this form's route ends with a final document, {product} makes the PDF from the approved answers with this template, unless the route chooses its own."
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-1">
              <label htmlFor="form-final-template" className="text-sm font-medium">
                {t("builder.settings.final.template", "Final document template")}
              </label>
              <Select
                value={form.final_template_id === null ? "none" : String(form.final_template_id)}
                disabled={readOnly || publicBusy}
                onValueChange={(value) => onFinalDocument({ final_template_id: value === "none" ? null : Number(value) })}
              >
                <SelectTrigger id="form-final-template">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">{t("builder.settings.final.none", "None chosen")}</SelectItem>
                  {form.final_template_id !== null && !(finalTemplates ?? []).some((tpl) => tpl.id === form.final_template_id) && (
                    <SelectItem value={String(form.final_template_id)}>
                      {t("builder.settings.final.hidden", "A template you can't see")}
                    </SelectItem>
                  )}
                  {(finalTemplates ?? []).map((tpl) => (
                    <SelectItem key={tpl.id} value={String(tpl.id)}>
                      {tpl.title}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            {documentFit}
            {form.final_document_to_applicant !== undefined && (
              <div className="space-y-1">
                <div className="flex items-center gap-3">
                  <Switch
                    id="form-final-applicant"
                    checked={form.final_document_to_applicant}
                    disabled={readOnly || publicBusy}
                    onCheckedChange={(checked) => onFinalDocument({ final_document_to_applicant: checked })}
                  />
                  <label htmlFor="form-final-applicant" className="text-sm font-medium">
                    {t("builder.settings.final.applicant", "The person who sent it can open the final document")}
                  </label>
                </div>
                <p className="text-xs text-muted-foreground">
                  {t("builder.settings.final.applicant.body", "They find it in My submissions once it is made.")}
                </p>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      {form.usual_answer_days !== undefined && (
        <Card>
          <CardHeader>
            <CardTitle>{t("builder.settings.usual", "How long an answer takes")}</CardTitle>
            <CardDescription>
              {t("builder.settings.usual.body", "The person who sent it sees this while they wait, so they know when to expect news.")}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-1">
            <label htmlFor="form-usual-answer" className="text-sm font-medium">
              {t("builder.settings.usual.days", "Usual time, in working days")}
            </label>
            <Input
              id="form-usual-answer"
              type="number"
              inputMode="numeric"
              min={1}
              max={60}
              step={1}
              className="w-32"
              value={settings.usual_answer_days}
              disabled={readOnly}
              onChange={(event) => onChange({ ...settings, usual_answer_days: event.target.value })}
              aria-describedby="form-usual-answer-hint"
            />
            <p id="form-usual-answer-hint" className="text-xs text-muted-foreground">
              {t("builder.settings.usual.hint", "Up to 60. Weekends and days you are closed are not counted. Leave it empty to say nothing.")}
            </p>
          </CardContent>
        </Card>
      )}

      {form.sent_back_email !== undefined && onSentBackEmail !== undefined && (
        <Card>
          <CardHeader>
            <CardTitle>{t("builder.settings.emails", "Emails to the person who sent it")}</CardTitle>
            <CardDescription>
              {t("builder.settings.emails.body", "For people who sign in to send this form. They go out in this workspace's name and language.")}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-5">
            <div className="space-y-1">
              <div className="flex items-center gap-3">
                <Switch
                  id="form-sent-back-email"
                  checked={form.sent_back_email}
                  disabled={readOnly || publicBusy}
                  onCheckedChange={onSentBackEmail}
                />
                <label htmlFor="form-sent-back-email" className="text-sm font-medium">
                  {t("builder.settings.emails.sentBack", "Email them when it is sent back for changes")}
                </label>
              </div>
              <p className="text-xs text-muted-foreground">
                {t("builder.settings.emails.sentBack.body", "The email carries the note and a link that opens the form to change it. It doesn't name who wrote the note.")}
              </p>
            </div>
            <BilingualField
              id="form-approved-email"
              label={t("builder.settings.emails.approved", "What the approval email says")}
              description={t(
                "builder.settings.emails.approved.body",
                "Optional, for example that it is ready to collect and where. Leave it empty for the standard sentence. A blank line starts a new paragraph."
              )}
              value={settings.approved_email}
              onChange={(approved_email) => onChange({ ...settings, approved_email })}
              disabled={readOnly}
              rows={4}
              maxLength={2000}
            />
            {form.final_document_to_applicant !== undefined && (
              <p className="text-xs text-muted-foreground">
                {form.final_document_to_applicant
                  ? t("builder.settings.emails.attached", "The final document is attached to the approval email when there is one. To keep it in the office, turn off “The person who sent it can open the final document” above.")
                  : t("builder.settings.emails.notAttached", "The approval email has no document attached, because the person who sent it can't open the final document.")}
              </p>
            )}
          </CardContent>
        </Card>
      )}

      {unfinished}

      {form.open_to_members !== undefined && (
        <Card>
          <CardHeader>
            <CardTitle>{t("builder.settings.members", "Open to members")}</CardTitle>
            <CardDescription>
              {t("builder.settings.members.body", "Let people in this workspace fill in this form, even if they cannot manage or read forms. They see only this form and their own submissions.")}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-2">
            <div className="flex items-center gap-3">
              <Switch
                id="form-members"
                checked={form.open_to_members}
                disabled={readOnly || publicBusy || form.status !== "published"}
                onCheckedChange={onMemberAccess}
              />
              <label htmlFor="form-members" className="text-sm font-medium">
                {form.open_to_members ? t("builder.settings.members.on", "Open to members") : t("builder.settings.members.off", "Not open to members")}
              </label>
            </div>
            {form.status !== "published" && (
              <p className="text-xs text-muted-foreground">{t("builder.settings.members.publishFirst", "Open the form first to turn this on.")}</p>
            )}
          </CardContent>
        </Card>
      )}

      <Card>
        <CardHeader>
          <CardTitle>{t("builder.settings.link", "Anyone with the link")}</CardTitle>
          <CardDescription>
            {t("builder.settings.link.body", "Open the form to visitors who have no account. Only questions a visitor can answer work here.")}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-3">
          <div className="flex items-center gap-3">
            <Switch
              id="form-public"
              checked={form.public_enabled}
              disabled={readOnly || publicBusy || form.status !== "published"}
              onCheckedChange={onPublicLink}
            />
            <label htmlFor="form-public" className="text-sm font-medium">
              {form.public_enabled ? t("builder.settings.link.on", "The link is open") : t("builder.settings.link.off", "The link is off")}
            </label>
          </div>
          {form.status !== "published" && (
            <p className="text-xs text-muted-foreground">{t("builder.settings.link.publishFirst", "Open the form first to turn its link on.")}</p>
          )}
          {form.public_requires_sign_in !== undefined && onSignInRequired !== undefined && (
            <div className="space-y-1">
              <div className="flex items-center gap-3">
                <Switch
                  id="form-public-sign-in"
                  checked={form.public_requires_sign_in}
                  disabled={readOnly || publicBusy}
                  onCheckedChange={onSignInRequired}
                />
                <label htmlFor="form-public-sign-in" className="text-sm font-medium">
                  {t("builder.settings.link.signIn", "People must sign in to send it")}
                </label>
              </div>
              <p className="text-xs text-muted-foreground">
                {t(
                  "builder.settings.link.signIn.body",
                  "Only members and customers of this workspace can send it, under their own name. Then a reviewer can send it back to them for changes."
                )}
              </p>
            </div>
          )}
          {form.public_url !== null && form.public_enabled && (
            <div className="flex flex-wrap items-center gap-2">
              <code dir="ltr" className="min-w-0 flex-1 truncate rounded-control bg-muted px-3 py-2 text-xs">
                {form.public_url}
              </code>
              <Button variant="outline" onClick={onCopyLink}>
                {t("builder.settings.link.copy", "Copy link")}
              </Button>
            </div>
          )}
          {form.public_url !== null && form.public_enabled && form.public_alias !== undefined && onShortLink !== undefined && (
            <FormShortLink key={form.public_alias ?? ""} url={form.public_url} alias={form.public_alias} disabled={readOnly || publicBusy} onChange={onShortLink} />
          )}
        </CardContent>
      </Card>
    </div>
  )
}
