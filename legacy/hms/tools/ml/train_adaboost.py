#!/usr/bin/env python3
"""M3 service-duration regression benchmark. Input CSV is exported by SIMRS admin."""
import argparse, json, os, sys, warnings
from datetime import datetime
import numpy as np, pandas as pd, joblib
from sklearn.compose import ColumnTransformer
from sklearn.ensemble import AdaBoostRegressor, RandomForestRegressor
from sklearn.impute import SimpleImputer
from sklearn.linear_model import LinearRegression
from sklearn.metrics import mean_absolute_error, mean_squared_error, r2_score
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import OneHotEncoder, StandardScaler
from sklearn.tree import DecisionTreeRegressor
from sklearn.model_selection import TimeSeriesSplit
CAT=['poli','source','visit_type','doctor_id']; NUM=['weekday','month','day','hour','queue_position']; TARGET='service_minutes'
def pipeline(model):
    num=Pipeline([('imputer',SimpleImputer(strategy='median')),('scale',StandardScaler())])
    cat=Pipeline([('imputer',SimpleImputer(strategy='most_frequent')),('onehot',OneHotEncoder(handle_unknown='ignore'))])
    return Pipeline([('preprocess',ColumnTransformer([('num',num,NUM),('cat',cat,CAT)])),('model',model)])
def score(y,p):
    return {'mae':round(float(mean_absolute_error(y,p)),4),'rmse':round(float(np.sqrt(mean_squared_error(y,p))),4),'r2':round(float(r2_score(y,p)),4) if len(y)>1 else None}
def main():
    a=argparse.ArgumentParser(); a.add_argument('--input',required=True); a.add_argument('--output-dir',required=True); args=a.parse_args()
    os.makedirs(args.output_dir,exist_ok=True); df=pd.read_csv(args.input)
    required=['visit_date']+CAT+NUM+[TARGET]; missing=[c for c in required if c not in df]
    if missing: raise ValueError('Kolom tidak lengkap: '+', '.join(missing))
    df=df.replace([np.inf,-np.inf],np.nan); df[TARGET]=pd.to_numeric(df[TARGET],errors='coerce')
    df['visit_date']=pd.to_datetime(df['visit_date'],errors='coerce'); df=df.dropna(subset=[TARGET,'visit_date'])
    df=df[(df[TARGET]>0)&(df[TARGET]<=480)].sort_values('visit_date').reset_index(drop=True)
    if len(df)<10: raise ValueError(f'Data valid hanya {len(df)} baris; minimal 10, disarankan 100–200+.')
    X=df[CAT+NUM]; y=df[TARGET].astype(float); split=max(1,min(len(df)-1,int(len(df)*.8)))
    Xtr,Xte=X.iloc[:split],X.iloc[split:]; ytr,yte=y.iloc[:split],y.iloc[split:]
    models={'Linear Regression':LinearRegression(),'Random Forest':RandomForestRegressor(n_estimators=250,max_depth=10,min_samples_leaf=2,random_state=42,n_jobs=-1),'AdaBoost Regression':AdaBoostRegressor(estimator=DecisionTreeRegressor(max_depth=3,min_samples_leaf=2,random_state=42),n_estimators=150,learning_rate=.05,loss='linear',random_state=42)}
    results=[]; fitted={}
    for name,est in models.items():
        p=pipeline(est); p.fit(Xtr,ytr); results.append({'model':name,**score(yte,p.predict(Xte))}); fitted[name]=p
    cv={}; folds=min(5,max(2,len(Xtr)//5))
    if len(Xtr)>=8:
        for name,est in models.items():
            vals=[]
            for tr,va in TimeSeriesSplit(n_splits=folds).split(Xtr):
                p=pipeline(est); p.fit(Xtr.iloc[tr],ytr.iloc[tr]); vals.append(mean_absolute_error(ytr.iloc[va],p.predict(Xtr.iloc[va])))
            cv[name]={'folds':len(vals),'mean_mae':round(float(np.mean(vals)),4),'std_mae':round(float(np.std(vals)),4)}
    best=min(results,key=lambda r:r['mae']); joblib.dump(fitted[best['model']],os.path.join(args.output_dir,'m3_best_model.joblib'))
    out={'status':'success','trained_at':datetime.now().astimezone().isoformat(timespec='seconds'),'dataset_rows':len(df),'train_rows':len(Xtr),'test_rows':len(Xte),'split_method':'Chronological 80:20 (oldest to newest)','target':TARGET,'features':CAT+NUM,'models':results,'time_series_cv':cv,'best_model':best['model'],'best_metrics':best,'notes':'MAE/RMSE dalam menit. R² negatif tetap dilaporkan. Model perlu validasi operasional sebelum digunakan untuk keputusan.'}
    with open(os.path.join(args.output_dir,'m3_metrics.json'),'w',encoding='utf-8') as f: json.dump(out,f,ensure_ascii=False,indent=2)
    print(json.dumps(out,ensure_ascii=False))
if __name__=='__main__':
    warnings.filterwarnings('ignore',category=FutureWarning)
    try: main()
    except Exception as e: print(json.dumps({'status':'error','message':str(e)},ensure_ascii=False)); sys.exit(1)
