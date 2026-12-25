"use client"

import { useCallback } from "react"
import { useTranslation } from "../i18n/useTranslation"
import { roleLabel } from "./role-label"

/**
 * A role's name in the reader's language: the one its plugin gives (SDK
 * 1.258, the `roles` translations), or one a workspace wrote in Translations,
 * else {@link roleLabel}. For display only: what is sent stays the stored name.
 */
export function useRoleLabel(): (name: string) => string {
  const t = useTranslation("roles")
  // @i18n-dynamic-ignore: role names come from plugins and workspaces, so no list in the code can hold them.
  return useCallback((name: string) => (name === "" ? "" : t(name, roleLabel(name))), [t])
}

/** A role's description, in the reader's language when Whity wrote it. One a person wrote stays as it is. */
export function useRoleDescription(): (text: string) => string {
  const t = useTranslation("roles")
  // @i18n-dynamic-ignore: the key is the description itself; the server answers it for the roles Whity makes.
  return useCallback((text: string) => (text === "" ? "" : t(text, text)), [t])
}
