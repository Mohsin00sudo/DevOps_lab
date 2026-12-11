"""Hybrid intrusion detector: a supervised classifier plus a novelty detector.

The Logistic Regression pipeline recognises attack types it saw in training, but
it detects only about a quarter of the attack types that are new in KDDTest+.
This class adds a PCA reconstruction-error detector fitted on *normal* traffic
only. A record that does not look like normal traffic is flagged as an attack
even when the classifier calls it normal.

The alarm threshold is a quantile of the scores of normal validation records
(a fixed false-alarm budget), so KDDTest+ is never used to tune the model.

The class lives in this module, not in the notebook, so that joblib can
unpickle the model bundle inside the Flask API and in CI.
"""
import numpy as np
from sklearn.decomposition import PCA


class HybridIntrusionDetector:
    def __init__(self, classifier, n_components=0.95, false_alarm_budget=0.05,
                 positive_class="attack", random_state=42):
        self.classifier = classifier          # fitted sklearn Pipeline (preprocess + model)
        self.n_components = n_components      # PCA variance kept for normal traffic
        self.false_alarm_budget = false_alarm_budget
        self.positive_class = positive_class
        self.random_state = random_state

    @property
    def classes_(self):
        return self.classifier.classes_

    def _embed(self, X):
        z = self.classifier.named_steps["preprocess"].transform(X)
        return z.toarray() if hasattr(z, "toarray") else np.asarray(z, dtype=float)

    def fit_novelty(self, X_normal_train, X_normal_val):
        """Fit PCA on normal training rows; set the threshold on normal validation rows."""
        self.pca_ = PCA(n_components=self.n_components,
                        random_state=self.random_state).fit(self._embed(X_normal_train))
        self.threshold_ = float(np.quantile(self.anomaly_score(X_normal_val),
                                            1 - self.false_alarm_budget))
        return self

    def anomaly_score(self, X):
        """Squared reconstruction error: how far a record is from normal traffic."""
        z = self._embed(X)
        return ((z - self.pca_.inverse_transform(self.pca_.transform(z))) ** 2).sum(axis=1)

    def novelty_flag(self, X):
        return self.anomaly_score(X) > self.threshold_

    def predict(self, X):
        known = self.classifier.predict(X)
        return np.where(self.novelty_flag(X), self.positive_class, known)

    def predict_proba(self, X):
        """Probabilities of the supervised classifier (the novelty part is a separate flag)."""
        return self.classifier.predict_proba(X)
