import { C as t, _ as p, ak as v, G as N, T as E, H as C } from "./indexWPE-15uE9Y9U.js";
const k = "_field_crzny_14", P = "_textarea_crzny_32", R = "_title_crzny_44 body-sm-medium", T = "_description_crzny_50 body-sm-regular", s = {
  "excludes-wrap": "_excludes-wrap_crzny_1",
  field: k,
  textarea: P,
  "text-wrapper": "_text-wrapper_crzny_38",
  title: R,
  description: T,
  "sr-only": "_sr-only_crzny_56 _srOnly_3flyt_1"
}, H = (e) => {
  const u = (c) => {
    e.excludesUpdater(c.target.value, e.type);
  }, d = `exclude-files-${e.type}`, _ = ({ type: c }) => {
    const { current_migration: m, local_site: h, remote_site: x } = N(
      (i) => i.migrations
    ), y = () => {
      const { intent: i } = m, o = i === "pull", n = o ? x : h, {
        themes_path: g,
        plugins_path: w,
        muplugins_path: f,
        content_dir: b,
        root_path: j
      } = n.site_details, r = o ? n.path : n.this_path, a = (l, z) => l === void 0 ? null : l.replace(z, "").replace(/^\/|\/$/g, "");
      switch (c) {
        case "themes":
          return a(g, r) ?? "wp-content/themes";
        case "plugins":
          return a(w, r) ?? "wp-content/plugins";
        case "muplugins":
          return a(f, r) ?? "wp-content/mu-plugins";
        case "media":
          const l = o ? n.wp_upload_dir : n.this_wp_upload_dir;
          return a(l, r) ?? "wp-content/uploads";
        case "others":
          return a(b, r) ?? "wp-content";
        case "root":
          return a(j, r) ?? "/";
        default:
          return "";
      }
    };
    return /* @__PURE__ */ t.jsx("p", { className: s.description, children: E(
      C(
        p(
          'Use <a href="%s" target="_blank" rel="noopener noreferrer">gitignore patterns</a> to exclude files relative to <code>%s</code>',
          "wp-migrate-db"
        ),
        "https://deliciousbrains.com/wp-migrate-db-pro/doc/ignored-files/",
        y()
      )
    ) });
  };
  return /* @__PURE__ */ t.jsxs("div", { className: s["excludes-wrap"], children: [
    /* @__PURE__ */ t.jsxs("div", { className: s["text-wrapper"], children: [
      /* @__PURE__ */ t.jsxs("h4", { className: s.title, id: d, children: [
        p("Excluded Files", "wp-migrate-db"),
        /* @__PURE__ */ t.jsxs("span", { className: s["sr-only"], children: [
          " ",
          e.type
        ] })
      ] }),
      /* @__PURE__ */ t.jsx(_, { type: e.type })
    ] }),
    /* @__PURE__ */ t.jsx(
      v,
      {
        name: `exclude-files-${e.type}`,
        onChange: u,
        value: e.excludes || "",
        "aria-labelledby": d,
        resizable: !1,
        scrollbar: !0,
        spellCheck: !1,
        fieldClassName: s.field,
        className: s.textarea
      }
    )
  ] });
};
export {
  H as E
};
//# sourceMappingURL=ExcludeFiles-B_OZV6nX.js.map
