import { B as F, C as a, D as q, _ as s, E as A, F as P, G as S, H as N, J as O, K as G, L as U, M as C, N as M, P as R, O as b, Q as D, T as B, V as E, W as H, s as J, X as V, Y as z, Z as K, $ as Q, a0 as W, a1 as X, a2 as Y } from "./indexWPE-15uE9Y9U.js";
import { E as Z } from "./ExcludeFiles-B_OZV6nX.js";
const ee = "_options_1japh_7", ae = "_option_1japh_7", l = {
  "media-files-body": "_media-files-body_1japh_1",
  options: ee,
  option: ae,
  "option-label": "_option-label_1japh_29 body-sm-medium",
  "option-description": "_option-description_1japh_34 body-xs-regular",
  "option-chip": "_option-chip_1japh_39",
  "option-datepicker": "_option-datepicker_1japh_43",
  "radio-wrapper": "_radio-wrapper_1japh_47"
}, ie = (e) => ({
  media_files: e.media_files
}), se = ({ media_files: e, updateMFDate: i }) => {
  const t = e.date;
  let o;
  return !t || t === "" ? o = /* @__PURE__ */ new Date() : o = new Date(t), /* @__PURE__ */ a.jsx(
    q,
    {
      name: "media-since-date-time",
      type: "datetime-local",
      value: A(o),
      onChange: (n) => {
        i(new Date(n.target.value).toISOString());
      },
      "aria-label": s(
        "Upload media that were added or updated after date and time",
        "wp-migrate-db"
      )
    }
  );
}, te = F(ie, { updateMFDate: P })(se), ne = {
  "summary-details": "_summary-details_1b3qf_1 body-xs-regular"
}, oe = () => {
  const e = S((d) => d.media_files), { option: i, last_migration: t, date: o } = e, n = s(
    "since the beginning of time will be migrated",
    "wp-migrate-db"
  ), p = {
    new_subsequent: t ? N(
      s("since %s will be migrated", "wp-migrate-db"),
      O(t)
    ) : n,
    new: o ? N(
      s("since %s will be migrated", "wp-migrate-db"),
      O(o)
    ) : n,
    all: n
  };
  return /* @__PURE__ */ a.jsx("div", { className: ne["summary-details"], children: p[i] || n });
}, le = (e) => {
  const i = e.profiles.profile_loading, t = G("panelsOpen", e), o = U("status", e), { loaded_profile: n } = e.profiles;
  return {
    isLoading: i,
    panel_info: e.panels,
    migration: e.migrations,
    current_migration: e.migrations.current_migration,
    addons: e.addons,
    media_files: e.media_files,
    status: o,
    panelsOpen: t,
    loaded_profile: n
  };
}, de = {
  pull: s("Pull", "wp-migrate-db"),
  push: s("Push", "wp-migrate-db"),
  savefile: s("Export", "wp-migrate-db")
}, re = (e) => {
  const { selected: i, labelledby: t } = e;
  return /* @__PURE__ */ a.jsx(
    Q,
    {
      wrapperClassName: l["radio-wrapper"],
      name: "media-option",
      checked: i,
      "aria-labelledby": t,
      readOnly: !0
    }
  );
}, y = (e) => {
  const {
    description: i,
    currentOption: t,
    intent: o,
    optionName: n,
    postDescription: p,
    className: d,
    label: m
  } = e, g = C(), f = (_) => {
    if (t === _)
      return null;
    g(e.setMediaOption(_));
  }, r = `media-${n}`;
  return (
    // eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
    /* @__PURE__ */ a.jsxs(
      "div",
      {
        onClick: () => {
          f(n);
        },
        className: `${l.option} ${d || ""}`,
        children: [
          /* @__PURE__ */ a.jsx(
            re,
            {
              labelledby: r,
              selected: n === t
            }
          ),
          /* @__PURE__ */ a.jsxs("div", { children: [
            /* @__PURE__ */ a.jsx("span", { id: r, className: l["option-label"], children: N(m, de[o]) }),
            /* @__PURE__ */ a.jsx("div", { className: l["option-description"], children: i }),
            p && /* @__PURE__ */ a.jsx("div", { className: l["option-chip"], children: /* @__PURE__ */ a.jsx(z, { color: "gray", size: "sm", children: p }) }),
            /* @__PURE__ */ a.jsx("div", { className: l["option-datepicker"], children: n === "new" && t === "new" && /* @__PURE__ */ a.jsx(te, {}) })
          ] })
        ]
      }
    )
  );
}, pe = (e) => {
  const { media_files: i, panelsOpen: t, status: o, migration: n } = e, { current_migration: p, local_site: d } = n, { intent: m, twoMultisites: g, localSource: f } = p, { enabled: r } = i, _ = C(), w = typeof i.available < "u" && !i.available, T = M(o, {
    name: "MF_INVALID_DATE"
  }), I = M(o, {
    name: "MF_OPTION_NULL"
  }), L = S((c) => c.multisite_tools), k = () => {
    const c = f && d.is_multisite === "false" || !f && d.is_multisite === "true";
    return !g && c ? s(
      "Copies all files to the uploads folder of the subsite",
      "wp-migrate-db"
    ) : s(
      "Copies all files from the uploads folder of the subsite",
      "wp-migrate-db"
    );
  }, u = {
    all: s("All uploads", "wp-migrate-db"),
    new: s("New and modified uploads by date", "wp-migrate-db"),
    new_subsequent: s("New and modified uploads", "wp-migrate-db")
  }, h = {
    all: L.enabled ? k() : s("Copies all files from the uploads folder", "wp-migrate-db"),
    new: s(
      "Copies new and modified files after a specific date",
      "wp-migrate-db"
    ),
    new_subsequent: s(
      "Copies new and modified files since the last migration",
      "wp-migrate-db"
    )
  }, $ = (c) => !K(t, "media_files") && i.option && i.enabled ? /* @__PURE__ */ a.jsxs(a.Fragment, { children: [
    u[i.option],
    /* @__PURE__ */ a.jsx(oe, {})
  ] }) : null, v = t.includes("media_files");
  let x = !1;
  r && !v && (x = !0);
  const j = [];
  return x && j.push("has-divider"), r && j.push("enabled"), /* @__PURE__ */ a.jsx("div", { className: "media-files", children: /* @__PURE__ */ a.jsx(
    R,
    {
      title: s("Media Uploads", "wp-migrate-db"),
      className: j.join(" "),
      panelName: "media_files",
      disabled: w,
      enabled: r,
      panelSummary: /* @__PURE__ */ a.jsx($, { disabled: w, labels: u, ...e }),
      forceDivider: x,
      callback: (c) => H(
        c,
        "media_files",
        v,
        r,
        w,
        e.addOpenPanel,
        e.removeOpenPanel,
        () => _(J(V))
      ),
      toggle: E(),
      hasInput: !0,
      children: /* @__PURE__ */ a.jsxs("div", { className: l["media-files-body"], children: [
        /* @__PURE__ */ a.jsxs("div", { className: "media-files-inner-wrap", children: [
          /* @__PURE__ */ a.jsxs("div", { className: l.options, children: [
            /* @__PURE__ */ a.jsx(
              y,
              {
                description: h.new_subsequent,
                label: u.new_subsequent,
                postDescription: i.last_migration && i.last_migration !== "" ? O(i.last_migration) : "",
                currentOption: i.option,
                optionName: "new_subsequent",
                intent: m,
                setMediaOption: b
              }
            ),
            /* @__PURE__ */ a.jsx(
              y,
              {
                description: h.all,
                label: u.all,
                currentOption: i.option,
                optionName: "all",
                intent: m,
                setMediaOption: b
              }
            ),
            /* @__PURE__ */ a.jsx(
              y,
              {
                description: h.new,
                label: u.new,
                currentOption: i.option,
                optionName: "new",
                intent: m,
                setMediaOption: b,
                className: "option-wrap"
              }
            )
          ] }),
          /* @__PURE__ */ a.jsx(
            Z,
            {
              ...e,
              excludes: i.excludes,
              excludesUpdater: e.updateMFExcludes,
              type: "media"
            }
          )
        ] }),
        T && /* @__PURE__ */ a.jsx(D, { type: "negative", children: B(
          s(
            'The date selected <a href="https://www.youtube.com/watch?v=G3AfIvJBcGo" target="_blank" rel="noopener noreferrer">is in the future</a>, please select a valid date.',
            "wp-migrate-db"
          )
        ) }),
        I && /* @__PURE__ */ a.jsx(D, { type: "negative", children: s("Please select a media option above.", "wp-migrate-db") })
      ] })
    }
  ) });
}, ue = F(le, {
  toggleMediaFiles: E,
  setMediaOption: b,
  addOpenPanel: Y,
  removeOpenPanel: X,
  updateMFExcludes: W,
  updateMFDate: P
})(pe);
export {
  ue as default
};
//# sourceMappingURL=MediaFiles-DwvmXUZj.js.map
