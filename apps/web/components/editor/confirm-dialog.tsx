'use client';
import { useCallback, useEffect, useRef, useState } from 'react';
export type Confirm = (title: string, message: string, action?: string) => Promise<boolean>;
export function useConfirmation(locked = false, authority?: AbortSignal) {
  const dialog = useRef<HTMLDialogElement>(null);
  const resolver = useRef<((value: boolean) => void) | null>(null);
  const trigger = useRef<HTMLElement | null>(null);
  const confirmAuthority = useRef<AbortSignal | undefined>(undefined);
  const [content, setContent] = useState<{ title: string; message: string; action: string } | null>(null);
  const confirm: Confirm = useCallback((title, message, action = 'Confirm') => {
    if (resolver.current || authority?.aborted) return Promise.resolve(false);
    trigger.current = document.activeElement as HTMLElement;
    confirmAuthority.current = authority;
    setContent({ title, message, action });
    return new Promise<boolean>(resolve => { resolver.current = resolve; });
  }, [authority]);
  useEffect(() => { if (content) dialog.current?.showModal(); }, [content]);
  useEffect(() => { if (locked || confirmAuthority.current?.aborted) dialog.current?.close(); }, [locked, authority]);
  useEffect(() => () => resolver.current?.(false), []);
  function finish(value: boolean) {
    const session = confirmAuthority.current;
    const previous = trigger.current;
    resolver.current?.(value && !session?.aborted); resolver.current = null;
    dialog.current?.close(); setContent(null);
    setTimeout(() => { if (!session?.aborted) previous?.focus(); }, 0);
  }
  const modal = <dialog className="editor-dialog" ref={dialog} aria-labelledby="confirm-title" aria-describedby="confirm-message" onClose={() => { if (resolver.current) finish(false); }} onCancel={event => { event.preventDefault(); finish(false); }}>
    {content && <><h2 id="confirm-title">{content.title}</h2><p id="confirm-message">{content.message}</p><div className="editor-actions"><button className="button button-secondary" autoFocus onClick={() => finish(false)}>Cancel</button><button className="button button-primary" onClick={() => finish(true)}>{content.action}</button></div></>}
  </dialog>;
  return { confirm, modal };
}
