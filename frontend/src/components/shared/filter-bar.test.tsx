import {
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from "@testing-library/react";
import { http, HttpResponse } from "msw";
import type { ReactNode } from "react";
import { createMemoryRouter, RouterProvider, useLocation } from "react-router";
import { afterEach, beforeAll, describe, expect, it } from "vitest";
import { Providers } from "@/app/providers";
import { range } from "@/test/range";
import {
  DataTable,
  type Column,
} from "@/components/shared/data-table/data-table";
import { server } from "@/test/setup";
import { FilterBar, type FilterField } from "./filter-bar";

// PK-00-P4-16: FilterBar (ui-prompts UI-4). Each field writes its URL parameter (`search`,
// `filter[…]`); DataTable reads them, asks the server again and goes back to page 1.

beforeAll(() => {
  Element.prototype.hasPointerCapture ??= () => false;
  Element.prototype.releasePointerCapture ??= () => {};
  Element.prototype.scrollIntoView ??= () => {};
});
afterEach(() => localStorage.clear());

type User = { id: number; name: string };
const users: User[] = Array.from({ length: 30 }, (_, i) => ({
  id: i + 1,
  name: `مستخدم ${i + 1}`,
}));
const columns: Column<User>[] = [
  { key: "name", header: "dev.components.table.columns.name", type: "text" },
];

const fields: FilterField[] = [
  { kind: "search", label: "dev.components.filters.search" },
  {
    kind: "select",
    name: "is_active",
    label: "dev.components.filters.status",
    options: [
      { value: "1", label: "dev.components.filters.active" },
      { value: "0", label: "dev.components.filters.inactive" },
    ],
  },
  {
    kind: "dateRange",
    name: "date",
    label: "dev.components.filters.date",
    quick: { month: { from: "2026-11-01", to: "2026-11-30" } },
  },
  { kind: "toggle", name: "overdue", label: "dev.components.filters.overdue" },
];

/** Shows the page's query string, as the address bar would. */
function Address() {
  return (
    <output data-testid="address">
      {decodeURIComponent(useLocation().search)}
    </output>
  );
}

function renderAt(path: string, ui: ReactNode) {
  const router = createMemoryRouter([{ path: "*", element: ui }], {
    initialEntries: [path],
  });
  return render(
    <Providers>
      <RouterProvider router={router} />
    </Providers>,
  );
}

const address = () => screen.getByTestId("address").textContent;

describe("FilterBar", () => {
  it("filters live in the URL and reload the table at page 1", async () => {
    const asked: URLSearchParams[] = [];
    server.use(
      http.get("*/api/v1/users", ({ request }) => {
        const url = new URL(request.url);
        asked.push(url.searchParams);
        const per = Number(url.searchParams.get("per_page"));
        const n = Number(url.searchParams.get("page"));
        return HttpResponse.json({
          data: users.slice((n - 1) * per, n * per),
          meta: { page: n, per_page: per, total: users.length },
        });
      }),
    );
    const last = () => Object.fromEntries(asked.at(-1)!);
    renderAt(
      "/users?filter[is_active]=1",
      <>
        <FilterBar fields={fields} />
        <DataTable
          caption="dev.components.table.usersCaption"
          columns={columns}
          urlFilters
          source={{
            queryKey: ["users", "filtered"],
            endpoint: "/api/v1/users",
          }}
          empty={{ text: "dev.components.table.empty" }}
        />
        <Address />
      </>,
    );

    // A reload keeps the filter: the first request already carries it, and the select shows it.
    await screen.findByText(range('1–25', '30'));
    expect(last()).toEqual({
      page: "1",
      per_page: "25",
      "filter[is_active]": "1",
    });
    expect(screen.getByRole("combobox", { name: "الحالة" })).toHaveTextContent(
      "نشط",
    );

    // On page 2, a new choice writes the URL and asks again from page 1.
    fireEvent.click(screen.getByRole("button", { name: "الصفحة التالية" }));
    await screen.findByText(range('26–30', '30'));
    fireEvent.keyDown(screen.getByRole("combobox", { name: "الحالة" }), {
      key: "Enter",
    });
    fireEvent.click(await screen.findByRole("option", { name: "معطَّل" }));
    await waitFor(() => expect(address()).toBe("?filter[is_active]=0"));
    await waitFor(() =>
      expect(last()).toEqual({
        page: "1",
        per_page: "25",
        "filter[is_active]": "0",
      }),
    );

    // Search waits for typing to stop, then writes `search`.
    const search = screen.getByRole("searchbox", {
      name: "بحث بالاسم أو البريد",
    });
    expect(search).toHaveAttribute("data-page-search");
    fireEvent.change(search, { target: { value: "سا" } });
    fireEvent.change(search, { target: { value: "سامر" } });
    expect(address()).toBe("?filter[is_active]=0");
    await waitFor(() =>
      expect(address()).toBe("?filter[is_active]=0&search=سامر"),
    );
    await waitFor(() =>
      expect(last()).toMatchObject({ page: "1", search: "سامر" }),
    );
    expect(asked.some((query) => query.get("search") === "سا")).toBe(false);

    // The date range writes its two ends; a quick choice fills both.
    fireEvent.click(screen.getByRole("button", { name: "هذا الشهر" }));
    await waitFor(() =>
      expect(last()).toMatchObject({
        "filter[date_from]": "2026-11-01",
        "filter[date_to]": "2026-11-30",
      }),
    );
    expect(screen.getByRole("textbox", { name: "من" })).toHaveValue(
      "01/11/2026",
    );

    // A toggle writes 1 while on.
    fireEvent.click(screen.getByRole("switch", { name: "المتأخرة فقط" }));
    await waitFor(() =>
      expect(last()).toMatchObject({ "filter[overdue]": "1" }),
    );

    // "مسح التصفية" clears every filter at once, and leaves when nothing is set.
    fireEvent.click(screen.getByRole("button", { name: "مسح التصفية" }));
    await waitFor(() => expect(address()).toBe(""));
    await waitFor(() => expect(last()).toEqual({ page: "1", per_page: "25" }));
    expect(
      screen.getByRole("searchbox", { name: "بحث بالاسم أو البريد" }),
    ).toHaveValue("");
    expect(screen.queryByRole("button", { name: "مسح التصفية" })).toBeNull();
  });

  it('on a phone the filters fold into one "تصفية" sheet that counts them', async () => {
    renderAt(
      "/users?filter[is_active]=1&filter[overdue]=1",
      <FilterBar fields={fields} />,
    );
    const open = screen.getByRole("button", { name: "تصفية (2)" });
    fireEvent.click(open);
    const sheet = await screen.findByRole("dialog", { name: "تصفية" });
    expect(
      within(sheet).getByRole("combobox", { name: "الحالة" }),
    ).toHaveTextContent("نشط");
    expect(
      within(sheet).getByRole("switch", { name: "المتأخرة فقط" }),
    ).toBeChecked();
    expect(
      within(sheet).getByRole("button", { name: "مسح التصفية" }),
    ).toBeInTheDocument();
  });

  it("a pause after a space keeps the space in the box", async () => {
    renderAt(
      "/users",
      <>
        <FilterBar fields={fields} />
        <Address />
      </>,
    );
    const search = screen.getByRole("searchbox", {
      name: "بحث بالاسم أو البريد",
    });
    fireEvent.change(search, { target: { value: "شركة " } });
    await waitFor(() => expect(address()).toBe("?search=شركة"));
    expect(search).toHaveValue("شركة ");
  });

  it('a table that does not read the address sends no filter of it', async () => {
    const asked: URLSearchParams[] = [];
    server.use(
      http.get('*/api/v1/users', ({ request }) => {
        asked.push(new URL(request.url).searchParams);
        return HttpResponse.json({ data: users.slice(0, 25), meta: { page: 1, per_page: 25, total: users.length } });
      }),
    );
    renderAt(
      '/users?search=سامر&filter[is_active]=1',
      <DataTable caption='dev.components.table.usersCaption' columns={columns} source={{ queryKey: ['users', 'unfiltered'], endpoint: '/api/v1/users' }} empty={{ text: 'dev.components.table.empty' }} />,
    );
    await screen.findByText(range('1–25', '30'));
    expect(Object.fromEntries(asked.at(-1)!)).toEqual({ page: '1', per_page: '25' });
  });

  it('a picker field writes filter[name] with the picked id', async () => {
    const partners = [
      { id: 7, code: 'C-001', name: 'شركة النور للمقاولات' },
      { id: 9, code: 'C-002', name: 'صيدلية الشفاء' },
    ];
    server.use(
      http.get('*/api/v1/partners', ({ request }) => {
        const search = new URL(request.url).searchParams.get('search') ?? '';
        const found = partners.filter((p) => p.code.includes(search) || p.name.includes(search));
        return HttpResponse.json({ data: found, meta: { page: 1, per_page: 25, total: found.length } });
      }),
      http.get('*/api/v1/partners/:id', ({ params }) => HttpResponse.json({ data: partners.find((p) => String(p.id) === params.id) })),
    );
    const picker: FilterField = { kind: 'picker', name: 'partner_id', label: 'dev.components.filters.customer', endpoint: '/api/v1/partners', display: { code: 'code', name: 'name' } };
    renderAt(
      '/invoices?filter[partner_id]=9',
      <>
        <FilterBar fields={[picker]} />
        <Address />
      </>,
    );

    // A reload shows the party of the address, read from the server by its id.
    const box = screen.getByRole('combobox', { name: 'العميل' });
    await waitFor(() => expect(box).toHaveValue('صيدلية الشفاء'));

    // Picking another writes its id; "مسح التصفية" removes it.
    fireEvent.change(box, { target: { value: 'النور' } });
    fireEvent.click(await screen.findByRole('option', { name: 'C-001 شركة النور للمقاولات' }));
    await waitFor(() => expect(address()).toBe('?filter[partner_id]=7'));
    expect(box).toHaveValue('شركة النور للمقاولات');
    fireEvent.click(screen.getByRole('button', { name: 'مسح التصفية' }));
    await waitFor(() => expect(address()).toBe(''));
    expect(box).toHaveValue('');
  });
});
