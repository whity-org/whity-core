import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { useWhityHost, type WebExtensionScreenProps } from '@whity/plugin-sdk/web';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { DataTable } from '@whity/ui/data-table';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Input } from '@whity/ui/input';
import { PageHeader } from '@whity/ui/page-header';

interface Item {
  id: number;
  name: string;
  status: 'open' | 'done';
}

const API = '/api/v1/{{slug}}/items';

/** Every word people read, in English and Arabic. */
const words = {
  about: { en: 'Everything your team is working on.', ar: 'كل ما يعمل عليه فريقك.' },
  add: { en: 'New item', ar: 'عنصر جديد' },
  name: { en: 'Name', ar: 'الاسم' },
  status: { en: 'Status', ar: 'الحالة' },
  open: { en: 'Open', ar: 'مفتوح' },
  done: { en: 'Done', ar: 'مكتمل' },
  finish: { en: 'Mark done', ar: 'إكمال' },
  reopen: { en: 'Open again', ar: 'إعادة الفتح' },
  save: { en: 'Save', ar: 'حفظ' },
  cancel: { en: 'Cancel', ar: 'إلغاء' },
  empty: { en: 'Nothing here yet', ar: 'لا يوجد شيء بعد' },
  failed: { en: 'That did not work. Try again.', ar: 'لم ينجح ذلك. حاول مرة أخرى.' },
};

export function ItemsScreen({ feature }: WebExtensionScreenProps) {
  const host = useWhityHost();
  const { request, toast, text } = host;
  const adding = host.path[0] === 'new'; // /admin/x/{{slug}}-items/new
  const [items, setItems] = useState<Item[] | null>(null);
  const [name, setName] = useState('');

  const load = useCallback(async () => {
    const response = await request(API);
    if (response.ok) setItems(((await response.json()) as { data: Item[] }).data);
    else {
      setItems([]);
      toast(text(words.failed), 'error');
    }
  }, [request, toast, text]);

  useEffect(() => {
    void load();
    // Once, when the screen opens.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const send = async (path: string, method: string, body: object) => {
    const response = await request(path, {
      method,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    if (response.ok) await load();
    else toast(text(words.failed), 'error');
    return response.ok;
  };

  const save = async (event: FormEvent) => {
    event.preventDefault();
    if (await send(API, 'POST', { name })) {
      setName('');
      host.navigate('');
    }
  };

  const canManage = host.can('{{table}}_items:manage');

  return (
    <>
      <PageHeader
        title={feature.label}
        description={text(words.about)}
        action={canManage ? <Button onClick={() => host.navigate('new')}>{text(words.add)}</Button> : undefined}
      />
      <DataTable<Item>
        columns={[
          { accessorKey: 'name', header: text(words.name) },
          {
            accessorKey: 'status',
            header: text(words.status),
            cell: (item) => (
              <Badge variant={item.status === 'open' ? 'default' : 'outline'}>{text(words[item.status])}</Badge>
            ),
          },
        ]}
        data={items ?? []}
        isLoading={items === null}
        getRowId={(item) => String(item.id)}
        emptyState={{ title: text(words.empty) }}
        rowActions={
          canManage
            ? (item) => (
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => void send(`${API}/${item.id}`, 'PATCH', { status: item.status === 'open' ? 'done' : 'open' })}
                >
                  {text(item.status === 'open' ? words.finish : words.reopen)}
                </Button>
              )
            : undefined
        }
      />
      <Dialog open={adding} onOpenChange={(open) => !open && host.navigate('')}>
        <DialogContent>
          <form onSubmit={(event) => void save(event)} className="space-y-4">
            <DialogHeader>
              <DialogTitle>{text(words.add)}</DialogTitle>
            </DialogHeader>
            <div className="space-y-1.5">
              <label htmlFor="name" className="block text-sm font-medium">{text(words.name)}</label>
              <Input id="name" value={name} onChange={(event) => setName(event.target.value)} maxLength={200} required autoFocus />
            </div>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => host.navigate('')}>
                {text(words.cancel)}
              </Button>
              <Button type="submit">{text(words.save)}</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  );
}
