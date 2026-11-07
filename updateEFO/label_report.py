"""Compare a glossary page title with the current OLS label."""


def norm_label(value):
    return value.replace("_", " ").strip().casefold()


def labels_match(title, label):
    return norm_label(title) == norm_label(label)


def _obo_prefix(term):
    obo_id = term.get("obo_id") or ""
    if ":" not in obo_id:
        return ""
    return obo_id.split(":", 1)[0].casefold()


def select_current_term(terms):
    """Prefer the defining ontology whose name matches the ID prefix.

    If nothing is defining and every copy has the same label, use that copy.
    """
    if not terms:
        return None
    defining = [term for term in terms if term.get("is_defining_ontology")]
    for term in defining:
        prefix = _obo_prefix(term)
        onto = (term.get("ontology_name") or "").casefold()
        if prefix and onto == prefix:
            return term
    if defining:
        return defining[0]
    labels = set()
    for term in terms:
        label = norm_label(term.get("label") or "")
        if label:
            labels.add(label)
    if len(labels) == 1:
        return terms[0]
    return None


def page_report(title, terms, link):
    """Lines for one glossary page. Empty when the title still matches."""
    selected = select_current_term(terms)
    if selected is None:
        return ["NOT_FOUND\t%s\t%s" % (title, link)]
    obo_id = selected.get("obo_id") or ""
    label = selected.get("label") or ""
    lines = []
    if selected.get("is_obsolete") and not selected.get("term_replaced_by"):
        lines.append("OBSOLETE\t%s\t%s\t%s" % (title, obo_id, label))
    if label and not labels_match(title, label):
        lines.append("LABEL_MISMATCH\t%s\t%s\t%s" % (title, label, obo_id))
    return lines


def duplicate_report(titles_by_id):
    """Same OLS ID on glossary titles that differ by more than case."""
    lines = []
    for obo_id in sorted(titles_by_id):
        by_case = {}
        for title in titles_by_id[obo_id]:
            by_case.setdefault(norm_label(title), title)
        if len(by_case) < 2:
            continue
        shown = [by_case[key] for key in sorted(by_case)]
        lines.append("DUPLICATE\t%s\t%s" % (obo_id, "\t".join(shown)))
    return lines
