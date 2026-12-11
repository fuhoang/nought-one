import { useLayoutEffect, useRef, useState } from 'react';

export type EditorOperation = {
  isCurrent: () => boolean;
  canReport: () => boolean;
};

export function useEditorOperation(authority: AbortSignal, disabled: boolean) {
  const active = useRef<EditorOperation | null>(null);
  const latest = useRef<EditorOperation | null>(null);
  const [busy, setBusy] = useState(false);

  useLayoutEffect(() => {
    function invalidate() {
      active.current = null;
      latest.current = null;
      setBusy(false);
    }
    authority.addEventListener('abort', invalidate);
    return () => {
      authority.removeEventListener('abort', invalidate);
      active.current = null;
      latest.current = null;
    };
  }, [authority]);

  function begin() {
    if (disabled || authority.aborted || active.current) return null;
    const operation: EditorOperation = {
      isCurrent: () => !authority.aborted && active.current === operation,
      canReport: () => !authority.aborted && latest.current === operation,
    };
    active.current = operation;
    latest.current = operation;
    setBusy(true);
    return operation;
  }

  function finish(operation: EditorOperation) {
    if (!operation.isCurrent()) return false;
    active.current = null;
    setBusy(false);
    return true;
  }

  return { active, busy, begin, finish };
}
