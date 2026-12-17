import { a3 as U, G as Y, Z, C as i, _ as l, T as w, a4 as J, a5 as ee, M as te, H as x, a6 as se, a7 as ie, P as ne, a8 as le, a9 as ae, $ as oe, aa as R, ab as ce, ac as re, Q as V, ad as C, W as de, N as ue, ae as W, af as me, B as pe, j as $, K as he, L as ge, ag as fe, ah as _e, a1 as xe, a2 as be, ai as we, aj as ve } from "./indexWPE-15uE9Y9U.js";
import { E as ye } from "./ExcludeFiles-B_OZV6nX.js";
const B = {
  name: "circle-check",
  size: 24,
  node: [
    ["circle", { cx: "12", cy: "12", r: "10", key: "1mglay" }],
    ["path", { d: "m16 9-5.5 5.5L8 12", key: "xofnsj" }]
  ],
  aliases: ["check-circle-2"]
};
B.node;
const je = U(B), H = {
  name: "circle-x",
  size: 24,
  node: [
    ["circle", { cx: "12", cy: "12", r: "10", key: "1mglay" }],
    ["path", { d: "m15 9-6 6", key: "1uzhvr" }],
    ["path", { d: "m9 9 6 6", key: "z0biqf" }]
  ],
  aliases: ["x-circle"]
};
H.node;
const z = U(H), Pe = ({
  panelsOpen: e,
  items: n,
  selected: s,
  selectedOption: o,
  title: r,
  type: a,
  summary: d
}) => {
  const { enabled: h } = Y(
    (_) => _.theme_plugin_files[a] || {}
  );
  if (Z(e, a) || !h)
    return null;
  if (["selected", "except"].includes(o) && s.length === 0)
    return /* @__PURE__ */ i.jsx("span", { className: "empty-warning", children: l("Empty selection", "wp-migrate-db") });
  const t = {
    muplugin_files: l("Selected mu-plugin files", "wp-migrate-db"),
    other_files: l("Selected other files", "wp-migrate-db"),
    root_files: l("Selected root files", "wp-migrate-db"),
    core_files: l("Export all Core files", "wp-migrate-db")
  }[a] || d;
  return /* @__PURE__ */ i.jsxs(i.Fragment, { children: [
    /* @__PURE__ */ i.jsx("div", { children: w(t) }),
    /* @__PURE__ */ i.jsx(
      J,
      {
        selectedItems: s,
        totalItems: n,
        stageName: r,
        option: o
      }
    )
  ] });
}, Se = "_notice_okn7s_1", Ee = "_title_okn7s_11 body-md-semibold", ke = "_divider_okn7s_17", Ne = "_list_okn7s_25", m = {
  notice: Se,
  title: Ee,
  divider: ke,
  list: Ne,
  "list-item": "_list-item_okn7s_34",
  "success-icon": "_success-icon_okn7s_41",
  "error-icon": "_error-icon_okn7s_42",
  "list-item-text": "_list-item-text_okn7s_58 body-md-regular"
}, Oe = () => /* @__PURE__ */ i.jsxs("div", { className: m.notice, children: [
  /* @__PURE__ */ i.jsx("h3", { className: m.title, children: l("Which root files should be migrated?", "wp-migrate-db") }),
  /* @__PURE__ */ i.jsx("hr", { className: m.divider }),
  /* @__PURE__ */ i.jsxs("ul", { className: m.list, children: [
    /* @__PURE__ */ i.jsxs("li", { className: m["list-item"], children: [
      /* @__PURE__ */ i.jsx(je, { className: m["success-icon"] }),
      /* @__PURE__ */ i.jsx("span", { className: m["list-item-text"], children: w(
        l(
          '<span class="include">Include</span> content files (documents, media) served by this site to prevent 404 errors at the destination.',
          "wp-migrate-db"
        )
      ) })
    ] }),
    /* @__PURE__ */ i.jsxs("li", { className: m["list-item"], children: [
      /* @__PURE__ */ i.jsx(z, { className: m["error-icon"] }),
      /* @__PURE__ */ i.jsx("span", { className: m["list-item-text"], children: w(
        l(
          '<span class="exclude">Exclude</span> platform-specific files that may be incompatible with the destination.',
          "wp-migrate-db"
        )
      ) })
    ] }),
    /* @__PURE__ */ i.jsxs("li", { className: m["list-item"], children: [
      /* @__PURE__ */ i.jsx(z, { className: m["error-icon"] }),
      /* @__PURE__ */ i.jsx("span", { className: m["list-item-text"], children: w(
        l(
          '<span class="exclude">Exclude</span> plugin-generated files as they often contain hard-coded paths and can be regenerated if needed.',
          "wp-migrate-db"
        )
      ) })
    ] })
  ] })
] }), $e = (e) => ({
  tables: "table",
  migrate: "migrate",
  import: "import",
  backup: "backup",
  media_files: "media",
  theme_files: "theme",
  themes: "theme",
  plugin_files: "plugin",
  plugins: "plugin",
  muplugin_files: "must-use plugin",
  muplugins: "must-use plugin",
  other_files: "other",
  others: "other",
  core_files: "core",
  core: "core",
  root_files: "root",
  root: "root",
  finalize: "finalize"
})[e.toLowerCase()] || e, Ce = {
  "panel-instructions": "_panel-instructions_p666b_1 body-sm-regular"
}, Fe = (e, n, s) => {
  let o = [];
  if (!Array.isArray(n))
    return o;
  const r = n.map((a) => a.path);
  switch (s[`${e}_option`]) {
    case "selected":
      s[`${e}_selected`].forEach((a) => {
        r.includes(a) && o.push(a);
      });
      break;
    case "except":
      s[`${e}_excluded`].forEach((a) => {
        r.includes(a) && o.push(a);
      });
      break;
    case "active":
      n.forEach((a) => {
        a.active && o.push(a.path);
      });
      break;
    case "new_updated":
      n.forEach((a) => {
        const d = me(
          a.sourceVersion,
          a.destinationVersion
        );
        ["add", "none", "up"].includes(d) && o.push(a.path);
      });
      break;
    case "all":
      o = r;
      break;
  }
  return o;
};
function Ie(e, n, s, o, r) {
  const a = Fe(
    r,
    Object.values(n),
    e
  ), d = {
    themes: "theme_files",
    plugins: "plugin_files",
    muplugins: "muplugin_files",
    others: "other_files",
    core: "core_files",
    root: "root_files"
  }, { enabled: h = !1 } = e[d[r]] || {}, g = s.includes(d[r]), f = ue(o, {
    name: `SELECTED_${r.toUpperCase()}_EMPTY`
  });
  return { enabled: h, isOpen: g, selected: a, selectionEmpty: f };
}
const v = (e, n) => {
  const {
    theme_plugin_files: s,
    panelsOpen: o,
    current_migration: r,
    remote_site: a,
    local_site: d
  } = e, { status: h, intent: g } = r, f = ee(e), p = te(), { title: u, type: t, panel_name: _, items: j } = n, E = () => g === "savefile" ? j : j.filter((c) => c.path.includes("wpe-site-migration") === !1), F = j.map((c) => c.path), q = (c) => {
    s[`${t}_option`] === "except" && e.updateExcluded(c, t), e.updateSelected(c, t);
  };
  let k = !1;
  const I = {
    ...["push", "pull"].includes(g) && {
      new_updated: x(
        l("New and updated %s versions", "wp-migrate-db"),
        $e(t)
      )
    },
    all: x(l("All %s", "wp-migrate-db"), t),
    active: x(l("Active %s", "wp-migrate-db"), t),
    selected: x(l("Selected %s", "wp-migrate-db"), t),
    except: x(
      l("All %s <b>except</b> those selected", "wp-migrate-db"),
      t
    )
  }, G = Object.entries(I).map(([c, S]) => ({
    value: c,
    label: w(S)
  })), { enabled: P, isOpen: T, selected: b, selectionEmpty: D } = Ie(
    s,
    j,
    o,
    h,
    t
  ), L = () => s[`${t}_option`] === "except" ? W(e.updateExcluded, F, b, t) : W(e.updateSelected, F, b, t), N = (c) => {
    const S = c.map((A) => A.path || A);
    s[`${t}_option`] === "except" ? e.updateExcluded(S, t) : e.updateSelected(S, t);
  };
  se.useEffect(() => {
    s[`${t}_option`] === "select" && p(e.updateSelected(b, t)), s[`${t}_option`] === "except" && e.updateExcluded(b, t);
  }, []), P && !T && (k = !0);
  const O = [], M = s[`${t}_option`] === "selected" || s[`${t}_option`] === "except";
  k && O.push("has-divider"), P && O.push("enabled");
  const K = {
    themes: "theme",
    plugins: "plugin",
    muplugins: "must-use plugin",
    others: "file or directory",
    core: "file or directory",
    root: "file or directory"
  }, Q = {
    muplugins: l(
      "Select any must-use plugins to be included in the migration.",
      "wp-migrate-db"
    ),
    others: l(
      "Select any other files and folders found in the <code>wp-content</code> directory to be included in the migration.",
      "wp-migrate-db"
    ),
    core: l(
      "Including WordPress core files ensures that the exported archive contains the exact version of WordPress installed on this site, which is helpful when replicating the site in a new environment. ",
      "wp-migrate-db"
    ),
    root: l(
      "Select any files and folders from your site's root directory to be included in the migration.",
      "wp-migrate-db"
    )
  }, X = ie(
    _,
    r,
    d,
    a
  );
  return /* @__PURE__ */ i.jsxs(
    ne,
    {
      title: u,
      className: O.join(" "),
      panelName: _,
      disabled: f,
      writable: X,
      enabled: P,
      forceDivider: k,
      callback: (c) => de(
        c,
        _,
        T,
        P,
        f,
        e.addOpenPanel,
        e.removeOpenPanel,
        () => p(C(_))
      ),
      toggle: C(_),
      hasInput: !0,
      bodyClass: "tpf-panel-body",
      panelSummary: /* @__PURE__ */ i.jsx(
        Pe,
        {
          ...e,
          disabled: f,
          items: E(),
          selectedOption: s[`${t}_option`],
          selected: b,
          title: u,
          type: _,
          summary: I[s[`${t}_option`]]
        }
      ),
      children: [
        /* @__PURE__ */ i.jsxs("div", { className: "tpf-panel-row", children: [
          /* @__PURE__ */ i.jsxs("div", { className: "tpf-panel-column", children: [
            ["others", "muplugins", "core", "root"].includes(t) && /* @__PURE__ */ i.jsxs("p", { className: Ce["panel-instructions"], children: [
              w(Q[t]),
              t === "core" && /* @__PURE__ */ i.jsx(
                le,
                {
                  link: "https://deliciousbrains.com/wp-migrate-db-pro/doc/full-site-exports/",
                  content: l(
                    "Learn When to Include Core Files",
                    "wp-migrate-db"
                  ),
                  utmContent: "wordpress-core-files-panel",
                  utmCampaign: "wp-migrate-documentation",
                  anchorLink: "wordpress-core-files"
                }
              )
            ] }),
            ["themes", "plugins"].includes(t) && /* @__PURE__ */ i.jsx(
              ae,
              {
                "aria-label": x(l("%s options", "wp-migrate-db"), t),
                children: G.map((c) => /* @__PURE__ */ i.jsx(
                  oe,
                  {
                    name: `${t}-options`,
                    value: c.value,
                    checked: s[`${t}_option`] === c.value,
                    onChange: () => p(R(c.value, t)),
                    label: c.label
                  },
                  c.value
                ))
              }
            ),
            t !== "core" && /* @__PURE__ */ i.jsx(
              ce,
              {
                id: `${t}-multiselect`,
                options: E(),
                extraLabels: "",
                stateManager: q,
                selected: b,
                visible: !0,
                disabled: !M,
                updateSelected: N,
                selectInverse: L,
                showOptions: !1,
                type: t,
                themePluginOption: s[`${t}_option`]
              }
            )
          ] }),
          !["core", "root"].includes(t) && /* @__PURE__ */ i.jsx(
            ye,
            {
              ...e,
              excludes: s[`${t}_excludes`],
              excludesUpdater: e.updateExcludes,
              type: t
            }
          ),
          t === "root" && /* @__PURE__ */ i.jsx("div", { className: "root-files-notice-wrapper", children: /* @__PURE__ */ i.jsx(Oe, {}) })
        ] }),
        t !== "core" && M && /* @__PURE__ */ i.jsx(
          re,
          {
            items: E(),
            onSelectAll: N,
            onDeselectAll: () => N([]),
            onInvertSelection: () => L()
          }
        ),
        D && s[`${t}_option`] === "selected" && /* @__PURE__ */ i.jsx(V, { type: "negative", children: x(
          l(
            "Please select at least one %s for migration",
            "wp-migrate-db"
          ),
          K[t]
        ) }),
        D && s[`${t}_option`] === "except" && /* @__PURE__ */ i.jsx(V, { type: "negative", children: x(
          l(
            "Please select at least one %s to exclude from migration",
            "wp-migrate-db"
          ),
          t === "themes" ? "theme" : "plugin"
        ) })
      ]
    }
  );
}, Te = (e) => {
  const n = $("current_migration", e), s = $("local_site", e), o = $("remote_site", e), r = he("panelsOpen", e), a = ge("stages", e), d = fe("status", e);
  return {
    theme_plugin_files: e.theme_plugin_files,
    current_migration: n,
    local_site: s,
    remote_site: o,
    panelsOpen: r,
    stages: a,
    status: d
  };
};
function y(e, n) {
  const s = {};
  return ["themes", "plugins", "muplugins", "others", "core", "root"].forEach(
    (o, r) => {
      const a = n === "pull" ? e.remote_site.site_details[o] : e.local_site.site_details[o], d = n === "pull" || n === "savefile" ? e.local_site.site_details[o] : e.remote_site.site_details[o];
      let h = a;
      const g = [], f = (p) => {
        if (d) {
          let u = d[p];
          if (u && u[0].hasOwnProperty("version"))
            return u[0].version;
        }
        return null;
      };
      for (const p in h) {
        let u = h[p];
        if (!u)
          continue;
        let t = {
          name: u[0].name,
          path: u[0].path,
          active: u[0].active
        };
        ["plugins", "themes"].includes(o) && n !== "savefile" && (t = {
          ...t,
          sourceVersion: u[0].version,
          destinationVersion: f(p)
        }), g.push(t);
      }
      return s[o] = g;
    }
  ), s;
}
const De = (e) => {
  const { intent: n } = e.current_migration, { themes: s } = y(e, n);
  return v(e, {
    title: l("Themes", "wp-migrate-db"),
    type: "themes",
    panel_name: "theme_files",
    items: s
  });
}, Le = (e) => {
  const { intent: n } = e.current_migration, { plugins: s } = y(e, n);
  return v(e, {
    title: l("Plugins", "wp-migrate-db"),
    type: "plugins",
    panel_name: "plugin_files",
    items: s
  });
}, Me = (e) => {
  const { intent: n } = e.current_migration, { muplugins: s } = y(e, n);
  return s.length === 0 ? null : v(e, {
    title: l("Must-Use Plugins", "wp-migrate-db"),
    type: "muplugins",
    panel_name: "muplugin_files",
    items: s
  });
}, Ae = (e) => {
  const { intent: n } = e.current_migration, { others: s } = y(e, n);
  return s.length === 0 ? null : v(e, {
    title: l("Other Files", "wp-migrate-db"),
    type: "others",
    panel_name: "other_files",
    items: s
  });
}, Ve = (e) => {
  const { intent: n } = e.current_migration, { core: s } = y(e, n);
  return n !== "savefile" || s.length === 0 ? null : v(e, {
    title: l("WordPress Core Files", "wp-migrate-db"),
    type: "core",
    panel_name: "core_files",
    items: s
  });
}, We = (e) => {
  const { intent: n } = e.current_migration, { root: s } = y(e, n);
  return s.length === 0 ? null : v(e, {
    title: l("Root Files", "wp-migrate-db"),
    type: "root",
    panel_name: "root_files",
    items: s
  });
}, ze = (e) => /* @__PURE__ */ i.jsxs("div", { className: "theme-plugin-files", children: [
  /* @__PURE__ */ i.jsx(De, { ...e }),
  /* @__PURE__ */ i.jsx(Le, { ...e }),
  /* @__PURE__ */ i.jsx(Me, { ...e }),
  /* @__PURE__ */ i.jsx(Ae, { ...e }),
  /* @__PURE__ */ i.jsx(Ve, { ...e }),
  /* @__PURE__ */ i.jsx(We, { ...e })
] }), He = pe(Te, {
  toggleThemePluginFiles: C,
  updateTPFOption: R,
  updateSelected: ve,
  updateExcluded: we,
  addOpenPanel: be,
  removeOpenPanel: xe,
  updateExcludes: _e
})(ze);
export {
  He as default
};
//# sourceMappingURL=ThemePluginFiles-ClNTJfYk.js.map
