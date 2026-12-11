import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from quality_gate import check, compute_metrics


def test_metrics_split_seen_and_unseen_attacks():
    attack_type = ["normal", "normal", "smurf", "smurf", "mailbomb", "mailbomb"]
    predicted = [False, True, True, True, True, False]
    m = compute_metrics(predicted, attack_type, seen_types={"normal", "smurf"})
    assert m["false_alarm_rate"] == 0.5
    assert m["unseen_attack_recall"] == 0.5
    assert m["recall"] == 0.75


def test_gate_fails_on_low_novel_attack_recall():
    rows = check({"unseen_attack_recall": 0.256, "false_alarm_rate": 0.08},
                 {"min_unseen_attack_recall": 0.60, "max_false_alarm_rate": 0.12})
    assert [ok for *_, ok in rows] == [False, True]
