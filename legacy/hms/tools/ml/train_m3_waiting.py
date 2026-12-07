#!/usr/bin/env python3
"""Train and profile historical outpatient waiting-time target from staging data."""
from pathlib import Path
from datetime import datetime
import json
import numpy as np
import pandas as pd

ROOT=Path(__file__).resolve().parent
DATA=ROOT/'data'/'m3_historical_waiting_dataset.csv'
OUT=ROOT/'output'
OUT.mkdir(exist_ok=True)
PROFILE=OUT/'m3_waiting_profile.json'
METRICS=OUT/'m3_waiting_metrics.json'

def write_json(path,obj):
 path.write_text(json.dumps(obj,indent=2,ensure_ascii=False),encoding='utf-8')

def main():
 if not DATA.exists():
  msg='Dataset historis waktu tunggu belum diekstrak dari staging database.'
  write_json(PROFILE,{'status':'dataset_missing','message':msg})
  write_json(METRICS,{'status':'dataset_missing','message':msg,'models':{}})
  print(msg); return 2
 df=pd.read_csv(DATA)
 target='wait_minutes'
 numeric=['registration_hour','weekday','month','queue_position']
 categorical=['poli','doctor_schedule_code','booking_channel']
 for c in numeric:
  if c not in df: df[c]=np.nan
 for c in categorical:
  if c not in df: df[c]='Tidak diketahui'
 df[target]=pd.to_numeric(df[target],errors='coerce')
 df=df.replace([np.inf,-np.inf],np.nan).dropna(subset=[target])
 df=df[(df[target]>=0)&(df[target]<=1440)].copy()
 for c in numeric: df[c]=pd.to_numeric(df[c],errors='coerce')
 for c in categorical: df[c]=df[c].fillna('Tidak diketahui').astype(str)
 sort=['visit_date','row_no'] if 'row_no' in df else ['visit_date']
 df=df.sort_values(sort,kind='mergesort').reset_index(drop=True)
 prof={'status':'profiled','target':target,'target_unit':'minutes','rows_after_cleaning':len(df),'predictors':numeric+categorical,'generated_at':datetime.now().astimezone().isoformat(timespec='seconds')}
 if len(df): prof['summary']={'mean':round(float(df[target].mean()),4),'median':round(float(df[target].median()),4),'min':round(float(df[target].min()),4),'max':round(float(df[target].max()),4)}
 write_json(PROFILE,prof)
 if len(df)<20:
  msg=f'Training waktu tunggu tidak dijalankan: {len(df)} baris; minimal 20 diperlukan untuk holdout dan TimeSeriesSplit.'
  write_json(METRICS,{'status':'insufficient_data','message':msg,'sample_count':len(df),'minimum_rows':20,'models':{},'generated_at':datetime.now().astimezone().isoformat(timespec='seconds')})
  print(msg); return 0
 from sklearn.compose import ColumnTransformer
 from sklearn.impute import SimpleImputer
 from sklearn.pipeline import Pipeline
 from sklearn.preprocessing import OneHotEncoder
 from sklearn.linear_model import LinearRegression
 from sklearn.ensemble import RandomForestRegressor,AdaBoostRegressor
 from sklearn.tree import DecisionTreeRegressor
 from sklearn.metrics import mean_absolute_error,mean_squared_error,r2_score
 from sklearn.model_selection import TimeSeriesSplit,cross_val_score
 numpipe=Pipeline([('imputer',SimpleImputer(strategy='median'))])
 catpipe=Pipeline([('imputer',SimpleImputer(strategy='most_frequent')),('onehot',OneHotEncoder(handle_unknown='ignore'))])
 prep=ColumnTransformer([('num',numpipe,numeric),('cat',catpipe,categorical)])
 stump=DecisionTreeRegressor(max_depth=3,min_samples_leaf=2,random_state=42)
 try: ada=AdaBoostRegressor(estimator=stump,n_estimators=100,learning_rate=.05,loss='linear',random_state=42)
 except TypeError: ada=AdaBoostRegressor(base_estimator=stump,n_estimators=100,learning_rate=.05,loss='linear',random_state=42)
 models={'Linear Regression':Pipeline([('prep',prep),('model',LinearRegression())]),'Random Forest':Pipeline([('prep',prep),('model',RandomForestRegressor(n_estimators=300,min_samples_leaf=2,random_state=42,n_jobs=-1))]),'AdaBoost Regression':Pipeline([('prep',prep),('model',ada)])}
 split=int(np.floor(len(df)*.8)); split=min(max(split,2),len(df)-2)
 X=df[numeric+categorical]; y=df[target].astype(float); Xt,Xv=X.iloc[:split],X.iloc[split:]; yt,yv=y.iloc[:split],y.iloc[split:]
 res={}
 for name,m in models.items():
  m.fit(Xt,yt); pred=m.predict(Xv)
  res[name]={'MAE':round(float(mean_absolute_error(yv,pred)),6),'RMSE':round(float(np.sqrt(mean_squared_error(yv,pred))),6),'R2':round(float(r2_score(yv,pred)),6) if len(yv)>=2 else None}
 splits=min(5,max(2,len(df)//5)); cv=TimeSeriesSplit(n_splits=splits); cvres={}
 for name,m in models.items():
  scores=-cross_val_score(m,X,y,cv=cv,scoring='neg_mean_absolute_error')
  cvres[name]={'TimeSeriesSplit_MAE_mean':round(float(scores.mean()),6),'TimeSeriesSplit_MAE_std':round(float(scores.std(ddof=1)) if len(scores)>1 else 0,6),'fold_scores':[round(float(s),6) for s in scores]}
 best=min(res,key=lambda n:res[n]['MAE'])
 write_json(METRICS,{'status':'trained','target':target,'sample_count':len(df),'train_samples':len(Xt),'test_samples':len(Xv),'split':'chronological_80_20','cross_validation_method':f'TimeSeriesSplit_{splits}_fold','models':res,'cross_validation':cvres,'best_model_by_holdout_MAE':best,'generated_at':datetime.now().astimezone().isoformat(timespec='seconds'),'features':numeric+categorical})
 print(f'Profiling dan training waktu tunggu selesai: {len(df)} baris. Model terbaik holdout MAE: {best}.')
 return 0
if __name__=='__main__': raise SystemExit(main())
