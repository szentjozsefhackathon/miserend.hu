import {Mass} from '../model/mass';
import {MassState, Suggestion} from '../model/suggestion';
import {ScriptUtil} from './script-util';
import {MassUtil} from './mass-util';
import {equals} from '@ngx-translate/core';

export class SuggestionUtil {

  public static generateSuggestions(
    masses: Map<number, Mass>,
    changes: Map<number, Mass>,
    deletedMasses: number[]
  ): Suggestion[] {

    const suggestions: Suggestion[] = [];

    // Kezeljük az új és módosított eseményeket
    changes.forEach((changedMass: Mass, id: number): void => {
      if (id < 0) {
        // Új esemény
        const suggestion: Suggestion = {
          ...(changedMass.periodId && {periodId: changedMass.periodId}),
          massState: MassState.NEW,
          changes: { ...changedMass },
        };
        if (suggestion.changes.id) {
          delete suggestion.changes.id;
        }
        suggestions.push(suggestion);
      } else {
        const original = masses.get(id);
        if (original) {
          const diff = SuggestionUtil.getMassChanges(original, changedMass);
          if (Object.keys(diff).length > 0) {
            suggestions.push({
              ...(changedMass.periodId && {periodId: changedMass.periodId}),
              massId: id,
              massState: MassState.MODIFIED,
              changes: diff,
            });
          }
        }
      }
    });

    // Kezeljük a törléseket
    for (const deletedId of deletedMasses) {
      suggestions.push({
        ...(masses.get(deletedId)?.periodId && {periodId: masses.get(deletedId)?.periodId}),
        massId: deletedId,
        massState: MassState.DELETED,
        changes: {},
      });
    }

    return suggestions;
  }

  public static generateInverseSuggestions(
    masses: Map<number, Mass>,
    suggestions: Suggestion[]
  ): {
    changes: Map<number, Mass>,
    changedMasses: number[],
    deletedMasses: number[],
    deletedDates: Map<number, string[]>
  } {
    const changes = new Map<number, Mass>();
    const deletedMasses: number[] = [];
    const changedMasses: number[] = [];
    const deletedDates = new Map<number, string[]>();

    for (const suggestion of suggestions) {
      switch (suggestion.massState) {
        case MassState.NEW: {
          const newMass = { ...suggestion.changes } as Mass;
          if (!newMass.id) {
            newMass.id = MassUtil.generateTmpMassId();
          }
          changes.set(newMass.id, newMass);
          break;
        }
        case MassState.MODIFIED: {
          if (suggestion.massId == null) continue;
          const originalMass = masses.get(suggestion.massId);
          if (!originalMass) continue;
          let dates:string[] =[];
          suggestion.changes['exdate']?.forEach((date:string) =>{
            if(!originalMass.exdate?.includes(date)){
              dates.push(date);
            }
          });
          // Merge-eljük az eredeti eseményt a változásokkal
          const updatedMass: Mass = {
            ...originalMass,
            ...suggestion.changes,
          };
          if(dates.length>0) {
            deletedDates.set(originalMass.id, dates);
            updatedMass.exdate = originalMass.exdate;
          }
          if(!equals(originalMass, updatedMass)) {
            changes.set(suggestion.massId, updatedMass);
          }
          changedMasses.push(originalMass.id);
          break;
        }
        case MassState.DELETED: {
          if (suggestion.massId != null) {
            deletedMasses.push(suggestion.massId);
          }
          break;
        }
      }
    }

    return { changes, changedMasses, deletedMasses, deletedDates };
  }


  /**
   * #352: igaz, ha a modified mise minden mezője megegyezik az eredetivel.
   * A getMassChanges-nek ugyanazt a logikáját használja, így a `generateSuggestions`
   * is ugyanúgy fog viselkedni rá: a no-op modosítás nem kerül a javaslatok közé.
   */
  public static isMassUnchanged(original: Mass, modified: Mass): boolean {
    return Object.keys(SuggestionUtil.getMassChanges(original, modified)).length === 0;
  }

  /*
   * #1027: csak az a változás, ami a kérésben is elmegy. Az undefined érték a JSON-ból
   * kimarad, a szerver pedig a hiányzó kulcsú mezőhöz nem nyúl. Ilyen a szerverről jött
   * mise `externalCalendarId`, `experiod` és `imported` kulcsa, amit a `createMass` nem ad
   * vissza: eddig ezek miatt minden mise „változott”, és üres javaslat ment ki. A kiürített
   * mező kifejezett null (#1022), az továbbra is változás.
   */
  private static getMassChanges(original: Mass, modified: Mass): any {
    const changes: any = {};
    for (const key in original) {
      const modifiedValue = (modified as any)[key];

      if (modifiedValue !== undefined && !SuggestionUtil.sameField(key, original, modified)) {
        changes[key] = modifiedValue;
      }
    }

    // Nézzük meg, ha a modified-ben van olyan kulcs, ami az original-ben nem
    for (const key in modified) {
      if (!(key in original) && (modified as any)[key] !== undefined) {
        changes[key] = (modified as any)[key];
      }
    }

    return changes;
  }

  /*
   * #ISSUE: a szerverről jött mise mezője más alakban jön, mint ahogy a szerkesztő
   * visszaadja, a jelentése mégis ugyanaz. A MySQL a JSON-oszlop kulcsait rendezi
   * (`freq`, `until`, `dtstart`, …), a szerkesztő `dtstart`, `until`, `freq` sorrendben
   * építi a szabályt. A régi sorok megjegyzése és típuslistája null, a szerkesztő ''-t és
   * []-t ad vissza. Ezek miatt a változatlan mentésből is javaslat lett.
   */
  private static sameField(key: string, original: Mass, modified: Mass): boolean {
    const a = (original as any)[key];
    const b = (modified as any)[key];
    switch (key) {
      case 'comment':
        return (a ?? '') === (b ?? '');
      case 'types':
        return SuggestionUtil.sameJson(a ?? [], b ?? []);
      case 'rrule':
        return SuggestionUtil.sameRule(original, modified);
      default:
        return SuggestionUtil.sameJson(a, b);
    }
  }

  /*
   * #ISSUE: az időszakos mise sorozatának határa a generált időszak vége, nem a tárolt
   * `until`. A szerver minden kifejtésnél felülírja (`CalMass::generateMassPeriodInstancesForYears`:
   * keresőindex, nyomtatás, iCal, sqlite), a naptár (`MassUtil.createCalendarEvent`) csak azt
   * nézi, van-e. Így a régi `…T23:59:59` és a szerkesztő `…T23:59`-e ugyanazt a sorozatot adja,
   * Adventnél a 12-24 és a 12-23 is. Az egyetlen alkalmas (`count: 1`) szabálynál az `until`
   * hiánya sem számít. Időszak nélkül a tárolt `until` a határ: ott az egyezés szigorú.
   */
  private static sameRule(original: Mass, modified: Mass): boolean {
    const a = original.rrule;
    const b = modified.rrule;
    if (!a || !b) {
      return SuggestionUtil.sameJson(a, b);
    }
    if (!SuggestionUtil.sameJson({...a, until: undefined}, {...b, until: undefined})) {
      return false;
    }
    const untilA = a.until || null;
    const untilB = b.until || null;
    if (untilA === untilB) {
      return true;
    }
    if (original.periodId == null || original.periodId !== modified.periodId) {
      return false;
    }
    return a.count === 1 || (untilA !== null && untilB !== null);
  }

  /** JSON szerinti egyezés, az objektumkulcsok sorrendjétől függetlenül. */
  private static sameJson(a: any, b: any): boolean {
    const rendezett = (_: string, v: any) => v && typeof v === 'object' && !Array.isArray(v)
      ? Object.fromEntries(Object.keys(v).sort().map(k => [k, v[k]]))
      : v;
    return JSON.stringify(a, rendezett) === JSON.stringify(b, rendezett);
  }

  public static mergeMasses(baseMasses: Mass[], suggestions: Suggestion[]): Mass[] {
    const updatedMassesMap = new Map<number, Mass>();

    for (const mass of baseMasses) {
      updatedMassesMap.set(mass.id, ScriptUtil.clone(mass));
    }

    for (const suggestion of suggestions) {
      switch (suggestion.massState) {
        case MassState.NEW:
          const newMass = suggestion.changes as Mass;
          newMass.id = MassUtil.generateTmpMassId();
          updatedMassesMap.set(newMass.id, ScriptUtil.clone(newMass));
          break;

        case MassState.MODIFIED:
          const existingMass = updatedMassesMap.get(suggestion.massId!);
          if (existingMass) {
            const modifiedMass = {
              ...existingMass,
              ...suggestion.changes
            };
            updatedMassesMap.set(modifiedMass.id, modifiedMass);
          }
          break;

        case MassState.DELETED:
          updatedMassesMap.delete(suggestion.massId!);
          break;
      }
    }

    return Array.from(updatedMassesMap.values());
  }

  public static modifiedSuggestions(suggestions: Suggestion[], acceptedSuggestions: Suggestion[]): boolean {
    if (suggestions.length !== acceptedSuggestions.length) {
      return true;
    }

    for (let i=0;i < suggestions.length; i++) {
      if (!ScriptUtil.deepEqual(suggestions.at(i)?.changes, acceptedSuggestions.at(i)?.changes)) {
        return true;
      }
      if (suggestions.at(i)?.massState !== acceptedSuggestions.at(i)?.massState) {
        return true;
      }
    }

    return false;
  }
}
