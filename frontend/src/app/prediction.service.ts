import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable } from 'rxjs';

export interface PredictionResponse {
  prediction: string | number;
  task: string;
  probabilities?: number[];
  classes?: string[];
  model_version?: string;
  disclaimer?: string;
  // v2.0 hybrid model: PCA novelty detector fitted on normal traffic only
  novelty?: { anomaly_score: number; threshold: number; flagged: boolean };
}

@Injectable({ providedIn: 'root' })
export class PredictionService {
  private http = inject(HttpClient);
  predict(payload: Record<string, string | number>): Observable<PredictionResponse> {
    return this.http.post<PredictionResponse>('/api/predict', payload);
  }
}
