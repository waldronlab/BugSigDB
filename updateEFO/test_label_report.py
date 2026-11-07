import unittest

from label_report import duplicate_report, labels_match, page_report, select_current_term


MONDO_TERMS = [
    {
        "ontology_name": "coho",
        "label": "Parkinson disease",
        "is_defining_ontology": False,
        "obo_id": "MONDO:0005180",
    },
    {
        "ontology_name": "mondo",
        "label": "Parkinson disease",
        "is_defining_ontology": True,
        "obo_id": "MONDO:0005180",
    },
]


class LabelReportTest(unittest.TestCase):
    def test_case_only_difference_matches(self):
        self.assertTrue(labels_match("Breast cancer", "breast cancer"))

    def test_apostrophe_is_a_real_difference(self):
        self.assertFalse(labels_match("Parkinson's disease", "Parkinson disease"))

    def test_defining_ontology_wins(self):
        term = select_current_term(MONDO_TERMS)
        self.assertEqual(term["ontology_name"], "mondo")

    def test_mismatch_uses_the_defining_label(self):
        lines = page_report("Parkinson's disease", MONDO_TERMS, "http://example/MONDO_0005180")
        self.assertEqual(
            lines,
            ["LABEL_MISMATCH\tParkinson's disease\tParkinson disease\tMONDO:0005180"],
        )

    def test_obsolete_without_replacement(self):
        terms = [{
            "ontology_name": "go",
            "label": "obsolete aging",
            "is_defining_ontology": True,
            "is_obsolete": True,
            "term_replaced_by": None,
            "obo_id": "GO:0007568",
        }]
        lines = page_report("Aging", terms, "http://example/GO_0007568")
        self.assertIn("OBSOLETE\tAging\tGO:0007568\tobsolete aging", lines)
        self.assertIn("LABEL_MISMATCH\tAging\tobsolete aging\tGO:0007568", lines)

    def test_replaced_obsolete_is_not_reported_as_obsolete(self):
        terms = [{
            "ontology_name": "efo",
            "label": "obsolete foo",
            "is_defining_ontology": True,
            "is_obsolete": True,
            "term_replaced_by": "http://example/replacement",
            "obo_id": "EFO:1",
        }]
        lines = page_report("Foo", terms, "http://example/EFO_1")
        self.assertFalse(any(line.startswith("OBSOLETE") for line in lines))

    def test_agreed_imported_label(self):
        terms = [
            {"ontology_name": "efo", "label": "interferon gamma", "is_defining_ontology": False, "obo_id": "PR:000000017"},
            {"ontology_name": "go", "label": "interferon gamma", "is_defining_ontology": False, "obo_id": "PR:000000017"},
        ]
        self.assertEqual(select_current_term(terms)["label"], "interferon gamma")

    def test_disagreeing_imports_are_not_a_label(self):
        terms = [
            {"ontology_name": "efo", "label": "one", "is_defining_ontology": False, "obo_id": "X:1"},
            {"ontology_name": "go", "label": "two", "is_defining_ontology": False, "obo_id": "X:1"},
        ]
        self.assertIsNone(select_current_term(terms))

    def test_duplicate_ids(self):
        lines = duplicate_report({
            "ORDO:101953": ["Rare dyslipidemia", "Polycystic ovary syndrome", "rare dyslipidemia"],
        })
        self.assertEqual(
            lines,
            ["DUPLICATE\tORDO:101953\tPolycystic ovary syndrome\tRare dyslipidemia"],
        )


if __name__ == "__main__":
    unittest.main()
